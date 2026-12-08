<?php

namespace App\Business\Http\Controllers;

use App\Business\Models\Account;
use App\Business\Models\Party;
use App\Business\Models\Payment;
use App\Business\Services\BooksException;
use App\Business\Services\PaymentService;
use App\Business\Services\WorkerService;
use App\Business\Support\Num;
use App\Support\CurrentShop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

/**
 * Business tools → Workers and pay (docs/BUSINESS_TOOLS_BUILD.md, part 11): what each worker is owed,
 * each worker's page (their statement: wages, shares from trips, advances, paid, balance), wages,
 * bonuses, deductions and payments, each undone from the worker's page.
 */
class WorkersController extends BusinessController
{
    public function index(WorkerService $workers): View
    {
        $this->settings();
        $rows = $workers->owedToAll();

        return view('seller.business.workers.index', ['rows' => $rows, 'total' => $rows->sum('total'), 'accounts' => $this->moneyAccounts()]);
    }

    public function show(Request $request, int $party, WorkerService $workers): View
    {
        $this->settings();
        $worker = $this->worker($workers, $party);
        [$from, $to] = $this->period($request);

        return view('seller.business.workers.show', [
            'worker' => $worker,
            'wages' => $workers->wagesOwed($worker),
            'statement' => $workers->statement($worker, $from, $to),
            'from' => $from,
            'to' => $to,
            'accounts' => $this->moneyAccounts(),
        ]);
    }

    public function entry(Request $request, int $party, WorkerService $workers): RedirectResponse
    {
        $this->settings();
        $worker = $this->worker($workers, $party);
        $data = $request->validate([
            'kind' => ['required', 'in:'.implode(',', WorkerService::KINDS)],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'date' => ['required', 'date', 'before_or_equal:today'],
            'note' => ['nullable', 'string', 'max:100'],
        ]);
        try {
            $workers->entry($worker, $data['kind'], Num::toInt((string) $data['amount'], Num::MONEY), $data['date'], $data['note'] ?? null, $request->user());
        } catch (BooksException $e) {
            return back()->withErrors(['worker' => $e->getMessage()]);
        }

        return back()->with('success', __('Saved.'));
    }

    public function pay(Request $request, int $party, PaymentService $payments, WorkerService $workers): RedirectResponse
    {
        $this->settings();
        $worker = $this->worker($workers, $party);
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'date' => ['required', 'date', 'before_or_equal:today'],
            'account_id' => ['required', 'integer'],
        ]);
        $account = Account::query()->where('is_money', true)->findOrFail($data['account_id']);
        $amount = Num::toInt((string) $data['amount'], Num::MONEY);
        $advance = $amount > max(0, $workers->wagesOwed($worker));
        try {
            $payments->record($worker, 'out', $amount, $data['date'], $account, 'cash', null, $advance ? __('Advance') : __('Wages'), [], $request->user(), 'wages_owed');
        } catch (BooksException $e) {
            return back()->withErrors(['worker' => $e->getMessage()]);
        }

        return back()->with('success', $advance ? __('Saved. More than was owed: the rest is an advance :name owes back.', ['name' => $worker->name]) : __('Payment to :name saved.', ['name' => $worker->name]));
    }

    /** Undo a wage, bonus or deduction (a reversing entry, on the same day; refused once the day is closed). */
    public function undoEntry(Request $request, int $party, int $entry, WorkerService $workers): RedirectResponse
    {
        $this->settings();
        $worker = $this->worker($workers, $party);
        try {
            $workers->undo($worker, $entry, $request->user());
        } catch (BooksException $e) {
            return back()->withErrors(['worker' => $e->getMessage()]);
        }

        return back()->with('success', __('Undone.'));
    }

    /** Undo a payment to the worker: of wages, or (by those who pay them on a trip) of shares. */
    public function voidPayment(Request $request, int $party, int $payment, WorkerService $workers, PaymentService $payments): RedirectResponse
    {
        $this->settings();
        $worker = $this->worker($workers, $party);
        $row = Payment::query()->where('party_id', $worker->getKey())->whereIn('against', ['wages_owed', 'shares_owed'])->findOrFail($payment);
        abort_if(! self::mayUndoPayment($row->against), 403);
        try {
            $payments->void($row, $request->user());
        } catch (BooksException $e) {
            return back()->withErrors(['worker' => $e->getMessage()]);
        }

        return back()->with('success', __('The payment is undone.'));
    }

    /** Wages are paid here; shares are paid on a trip, so undoing a share payment needs that right too. */
    public static function mayUndoPayment(?string $against): bool
    {
        return CurrentShop::can('seller.business.workers.payments.void') && ($against !== 'shares_owed' || CurrentShop::can('seller.business.trips.pay'));
    }

    /** A worker (WorkerService::people): ticked as a worker, archived or not, or ever booked wages or shares. */
    protected function worker(WorkerService $workers, int $party): Party
    {
        return $workers->people(true)->findOrFail($party);
    }

    /** @return array{0: Carbon, 1: Carbon} the statement's days: this year so far unless chosen */
    protected function period(Request $request): array
    {
        $parse = function (mixed $value, Carbon $default): Carbon {
            try {
                return is_string($value) && $value !== '' ? Carbon::parse($value)->startOfDay() : $default;
            } catch (\Throwable) {
                return $default;
            }
        };
        $to = $parse($request->query('to'), now()->startOfDay());
        $from = $parse($request->query('from'), $to->copy()->startOfYear());

        return $from->gt($to) ? [$to, $from] : [$from, $to];
    }
}
