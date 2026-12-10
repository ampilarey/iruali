<?php

namespace App\Business\Http\Controllers;

use App\Business\Billing\BusinessAccess;
use App\Business\Models\Account;
use App\Business\Models\Doc;
use App\Business\Models\EntryLine;
use App\Business\Models\Expense;
use App\Business\Models\Item;
use App\Business\Models\Party;
use App\Business\Models\Transfer;
use App\Business\Services\Books;
use App\Business\Services\BooksException;
use App\Business\Services\DocService;
use App\Business\Services\MoneyService;
use App\Business\Services\Reports;
use App\Business\Support\Num;
use App\Models\AiListing;
use App\Support\CurrentShop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Business tools → Money and reports (docs/BUSINESS_TOOLS_BUILD.md, part 6). */
class MoneyController extends BusinessController
{
    public const REPORTS = ['profit', 'position', 'money', 'gst', 'everything'];

    public function dashboard(Books $books, Reports $reports): View
    {
        $this->settings();
        $shop = $this->shop();
        $money = Account::query()->where('is_money', true)->get()->sum(fn (Account $account) => $books->balance($account));
        // What I owe as "What I own and owe" counts it: suppliers, wages, shares, GST...
        $position = $reports->position(today());
        // A link only to a page the shop has and the signed-in person may open (never a 404 or a 403)
        $link = fn (string $feature, string $route, array $parameters = []) => BusinessAccess::readable($shop, $feature) && CurrentShop::can($route) ? route($route, $parameters) : null;

        return view('seller.business.money.dashboard', [
            'cash' => $money,
            'owedToMe' => $books->balance('receivable'),
            'iOwe' => $position['total_liabilities'],
            'owing' => $position['liabilities'],
            'stock' => $books->balance('stock'),
            'profit' => $reports->profit(today()->startOfMonth(), today())['net'],
            'overdue' => Doc::query()->where('kind', 'sale')->where('status', 'posted')->whereColumn('paid', '<', 'total')->whereNotNull('due_date')->whereDate('due_date', '<', today()->toDateString())->count(),
            // A bill past its due date is overdue, not "due within a week": only bills due today to a week on are
            'billsOverdue' => Doc::query()->where('kind', 'purchase')->where('status', 'posted')->whereColumn('paid', '<', 'total')->whereNotNull('due_date')->whereDate('due_date', '<', today()->toDateString())->count(),
            'billsDue' => Doc::query()->where('kind', 'purchase')->where('status', 'posted')->whereColumn('paid', '<', 'total')->whereNotNull('due_date')->whereDate('due_date', '>=', today()->toDateString())->whereDate('due_date', '<=', today()->addDays(7)->toDateString())->count(),
            'low' => Item::query()->active()->where('tracks_stock', true)->whereNotNull('reorder_level')->whereColumn('stock_qty', '<=', 'reorder_level')->count(),
            'links' => [
                'cash' => route('seller.business.money.accounts'),
                'owed' => $link('selling', 'seller.business.owed'),
                'owe' => $link('buying', 'seller.business.owe'),
                'position' => route('seller.business.reports.show', 'position'),
                'stock' => $link('stock', 'seller.business.items.index'),
                'low' => $link('stock', 'seller.business.items.index', ['low' => 1]),
                'profit' => route('seller.business.reports.show', 'profit'),
            ],
            'shop' => $shop,
        ]);
    }

    public function accounts(Request $request, Books $books): View
    {
        $this->settings();
        $accounts = Account::query()->where('is_money', true)->where('archived', false)->orderBy('sort')->get();
        $chosen = $accounts->firstWhere('id', (int) $request->query('account')) ?? $accounts->first();

        return view('seller.business.money.accounts', [
            'accounts' => $accounts->map(fn (Account $account) => ['account' => $account, 'balance' => $books->balance($account)]),
            'chosen' => $chosen,
            'history' => $chosen ? EntryLine::query()->where('account_id', $chosen->getKey())->with('entry')->latest('id')->paginate(30)->withQueryString() : null,
            'transfers' => Transfer::query()->with(['from', 'to'])->latest('date')->latest('id')->limit(10)->get(),
        ]);
    }

    public function storeTransfer(Request $request, MoneyService $money): RedirectResponse
    {
        $this->settings();
        $data = $request->validate([
            'kind' => ['required', 'in:'.implode(',', Transfer::KINDS)],
            'from_account_id' => ['nullable', 'integer'],
            'to_account_id' => ['nullable', 'integer'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'date' => ['required', 'date', 'before_or_equal:today'],
            'note' => ['nullable', 'string', 'max:300'],
        ]);
        // The owner's own money in and out is the owner's to record (part 11)
        abort_if(in_array($data['kind'], Transfer::OWNERS, true) && ! $request->user()?->is($this->shop()), 403);
        $find = fn (?int $id) => $id ? Account::query()->where('is_money', true)->find($id) : null;
        try {
            $money->transfer($data['kind'], $find($data['from_account_id'] ?? null), $find($data['to_account_id'] ?? null), Num::toInt((string) $data['amount'], Num::MONEY), $data['date'], $data['note'] ?? null, $request->user());
        } catch (BooksException $e) {
            return back()->withInput()->withErrors(['transfer' => $e->getMessage()]);
        }

        return back()->with('success', __('Saved.'));
    }

    public function voidTransfer(Request $request, int $transfer, MoneyService $money): RedirectResponse
    {
        $this->settings();
        $row = Transfer::query()->findOrFail($transfer);
        // ...and to undo: undoing it changes the owner's money just as recording it does
        abort_if(in_array($row->kind, Transfer::OWNERS, true) && ! $request->user()?->is($this->shop()), 403);
        try {
            $money->voidTransfer($row, $request->user());
        } catch (BooksException $e) {
            return back()->withErrors(['transfer' => $e->getMessage()]);
        }

        return back()->with('success', __('Undone.'));
    }

    public function expenses(Request $request): View
    {
        $this->settings();

        return view('seller.business.money.expenses', [
            'expenses' => Expense::query()->with(['account', 'party', 'paidFrom', 'trip'])->latest('date')->latest('id')->paginate(30),
            'categories' => Account::query()->spendable()->orderBy('sort')->get(),
            // Left owed, an expense is a purchase from the person, paid under Buying: offered only with it
            'canOwe' => BusinessAccess::on($this->shop(), 'buying'),
            // A trip's expense is undone here only by someone who could undo it on the trip's page
            'canUndoTrip' => self::tripExpenseRefusal() === null,
            'accounts' => $this->moneyAccounts(),
            'people' => Party::query()->active()->pickable()->orderBy('name')->get(),
            'gst' => DocService::gstBasis(),
        ]);
    }

    public function storeExpense(Request $request, MoneyService $money): RedirectResponse
    {
        $this->settings();
        $data = $request->validate([
            'account_id' => ['required', 'integer'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'date' => ['required', 'date', 'before_or_equal:today'],
            'paid_from_id' => ['nullable', 'integer'],
            'party_id' => ['nullable', 'integer'],
            'gst' => ['nullable', 'boolean'],
            'note' => ['nullable', 'string', 'max:300'],
            'receipt' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
        ]);
        // Each id must be one of the shop's: another shop's is refused, never quietly dropped (unpaid, or nobody's)
        $category = Account::query()->where('type', 'expense')->findOrFail($data['account_id']);
        $paidFrom = ! empty($data['paid_from_id']) ? Account::query()->where('is_money', true)->findOrFail($data['paid_from_id']) : null;
        $party = ! empty($data['party_id']) ? Party::query()->pickable()->findOrFail($data['party_id']) : null;
        if ($paidFrom === null && ! BusinessAccess::on($this->shop(), 'buying')) {
            return back()->withInput()->withErrors(['expense' => __('Pick the cash or bank account it was paid from.')]);
        }
        try {
            $money->expense($category, Num::toInt((string) $data['amount'], Num::MONEY), $data['date'], $paidFrom, $party, $request->boolean('gst'), $data['note'] ?? null, $request->file('receipt'), null, $request->user());
        } catch (BooksException $e) {
            return back()->withInput()->withErrors(['expense' => $e->getMessage()]);
        }

        return back()->with('success', __('Expense saved.'));
    }

    public function voidExpense(Request $request, int $expense, MoneyService $money): RedirectResponse
    {
        $this->settings();
        $row = Expense::query()->findOrFail($expense);
        // A trip's expense follows the trip's rules, as on the trip's page: Trips writable, a role that may change trips
        if ($row->trip_id !== null && ($refused = self::tripExpenseRefusal()) !== null) {
            return back()->withErrors(['expense' => $refused]);
        }
        try {
            $money->voidExpense($row, $request->user());
        } catch (BooksException $e) {
            return back()->withErrors(['expense' => $e->getMessage()]);
        }

        return back()->with('success', __('Undone.'));
    }

    /** Why a trip's expense cannot be undone from Money by the signed-in person now, or null when it can. */
    protected static function tripExpenseRefusal(): ?string
    {
        return match (true) {
            ! BusinessAccess::on(CurrentShop::get(), 'trips') => __('Trips are not on for your shop now, so this trip expense cannot be undone.'),
            ! CurrentShop::can('seller.business.trips.expenses.void') => __('Your role cannot change trips, so this trip expense cannot be undone.'),
            default => null,
        };
    }

    /** A receipt photo, to the shop's own people only (the expense is looked up in the shop's books). */
    public function receipt(int $expense): Response
    {
        $this->settings();
        $row = Expense::query()->whereNotNull('receipt_path')->findOrFail($expense);
        abort_unless(Storage::disk(AiListing::DISK)->exists((string) $row->receipt_path), 404);

        return response((string) Storage::disk(AiListing::DISK)->get((string) $row->receipt_path), 200, [
            'Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=600', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function report(Request $request, string $report, Reports $reports): View|StreamedResponse
    {
        $this->settings();
        abort_unless(in_array($report, self::REPORTS, true), 404);
        abort_if($report === 'gst' && DocService::gstBasis() === 0 && (int) Doc::query()->where('gst', '>', 0)->count() === 0, 404);
        [$from, $to] = $this->period($request);
        $data = match ($report) {
            'profit' => $reports->profit($from, $to),
            'position' => $reports->position($to),
            'money' => $reports->money($from, $to),
            'gst' => $reports->gst($from, $to),
            default => $reports->everything($from, $to)->all(),
        };
        if ($request->query('format') === 'csv') {
            return $this->csv($report, $data, $from, $to);
        }

        return view('seller.business.money.report', ['report' => $report, 'data' => $data, 'from' => $from, 'to' => $to, 'shop' => $this->shop(), 'gst' => DocService::gstBasis() > 0]);
    }

    /**
     * @param  array<mixed>  $data
     */
    protected function csv(string $report, array $data, Carbon $from, Carbon $to): StreamedResponse
    {
        $m = fn (int $laari) => Num::toDecimal($laari, Num::MONEY);
        $rows = match ($report) {
            'profit' => array_merge(
                [['Section', 'Line', 'Amount (MVR)']],
                array_map(fn ($r) => ['Income', $r['name'], $m($r['amount'])], $data['income']),
                [['Cost of goods sold', '', $m($data['cogs'])], ['Gross profit', '', $m($data['gross'])]],
                array_map(fn ($r) => ['Expenses', $r['name'], $m($r['amount'])], $data['expenses']),
                [['Net profit', '', $m($data['net'])]],
            ),
            'position' => array_merge(
                [['Section', 'Line', 'Amount (MVR)']],
                array_map(fn ($r) => ['Owned', $r['name'], $m($r['amount'])], $data['assets']),
                [['Owned', 'Total', $m($data['total_assets'])]],
                array_map(fn ($r) => ['Owed', $r['name'], $m($r['amount'])], $data['liabilities']),
                [['Owed', 'Total', $m($data['total_liabilities'])]],
                array_map(fn ($r) => ['Owner', $r['name'], $m($r['amount'])], $data['equity']),
                [['Owner', 'Profit kept', $m($data['profit'])], ['Owner', 'Total', $m($data['total_equity'])]],
            ),
            'money' => array_merge([['Account', 'Opening', 'In', 'Out', 'Closing']], array_map(fn ($r) => [$r['name'], $m($r['opening']), $m($r['in']), $m($r['out']), $m($r['closing'])], $data)),
            'gst' => [['Line', 'Amount (MVR)'], ['GST on sales', $m($data['sales'])], ['GST on purchases', $m($data['purchases'])], ['GST due', $m($data['due'])]],
            default => array_merge([['Date', 'Entry', 'Description', 'Account', 'Person', 'Debit', 'Credit']], array_map(fn ($r) => array_values($r), $data)),
        };
        $name = 'business-'.$report.'-'.$from->toDateString().'-'.$to->toDateString().'.csv';

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fwrite($out, "\xEF\xBB\xBF");
            foreach ($rows as $row) {
                // A cell starting with = + - @ is written as text, never run as a formula by a spreadsheet
                fputcsv($out, array_map(fn ($cell) => is_string($cell) && preg_match('/^[=+\-@\t\r]/', $cell) && ! is_numeric($cell) ? "'".$cell : $cell, $row), ',', '"', '\\');
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return array{0: Carbon, 1: Carbon} this month so far unless chosen */
    protected function period(Request $request): array
    {
        $parse = function (mixed $value, Carbon $default): Carbon {
            try {
                return is_string($value) && $value !== '' ? Carbon::parse($value)->startOfDay() : $default;
            } catch (\Throwable) {
                return $default;
            }
        };
        $to = $parse($request->query('to'), today());
        $from = $parse($request->query('from'), $to->copy()->startOfMonth());

        return $from->gt($to) ? [$to, $from] : [$from, $to];
    }

    /** Whether a feature's link shows on the dashboard. */
    public static function readable(string $feature): bool
    {
        return BusinessAccess::readable(\App\Support\CurrentShop::get(), $feature);
    }
}
