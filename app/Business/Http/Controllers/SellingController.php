<?php

namespace App\Business\Http\Controllers;

use App\Business\Models\Account;
use App\Business\Models\Doc;
use App\Business\Models\Item;
use App\Business\Models\Party;
use App\Business\Models\Payment;
use App\Business\Services\Balances;
use App\Business\Services\Books;
use App\Business\Services\BooksException;
use App\Business\Services\CreditLimitException;
use App\Business\Services\DocService;
use App\Business\Services\InvoiceReminders;
use App\Business\Services\PaymentService;
use App\Business\Support\BusinessContext;
use App\Business\Support\Num;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

/** Business tools → Selling on invoice (docs/BUSINESS_TOOLS_BUILD.md, part 5): invoices, getting paid, who owes me. */
class SellingController extends BusinessController
{
    public function index(Request $request): View
    {
        $this->settings();
        $docs = Doc::query()->where('kind', 'sale')->with(['party', 'sellerOrder.order.user'])
            ->when($request->query('party'), fn ($q, $party) => $q->where('party_id', (int) $party))
            ->when($request->boolean('open'), fn ($q) => $q->where('status', 'posted')->whereColumn('paid', '<', 'total'))
            ->latest('date')->latest('id')->paginate(30)->withQueryString();

        return view('seller.business.selling.index', ['docs' => $docs]);
    }

    public function create(Request $request): View
    {
        $this->settings();
        // A saved draft opens in the same form, to finish and post or save again
        $draft = $request->query('draft') ? Doc::query()->where('kind', 'sale')->where('status', 'draft')->findOrFail((int) $request->query('draft')) : null;
        $prefill = $draft !== null ? DocService::draftLines($draft) : [];

        return view('seller.business.selling.form', [
            'draft' => $draft,
            'prefill' => $prefill,
            'customers' => Party::query()->active()->pickable()->where('is_customer', true)->orderBy('name')->get(),
            'items' => Item::query()->active()->orderBy('name')->get(),
            'accounts' => $this->moneyAccounts(),
            'rows' => min(30, max(3, count($prefill) + 1, (int) $request->query('lines', 5))),
            'gst' => DocService::gstBasis(),
            'party' => $draft !== null ? (int) $draft->party_id : (int) $request->query('party', 0),
        ]);
    }

    public function store(Request $request, DocService $docs): RedirectResponse
    {
        $this->settings();
        $data = $request->validate([
            'party_id' => ['nullable', 'integer'],
            'date' => ['required', 'date', 'before_or_equal:today'],
            'due_date' => ['nullable', 'date', 'after_or_equal:date'],
            'note' => ['nullable', 'string', 'max:500'],
            'lines' => ['required', 'array', 'max:30'],
            'lines.*.item_id' => ['nullable', 'integer'],
            'lines.*.description' => ['nullable', 'string', 'max:200'],
            'lines.*.quantity' => ['nullable', 'numeric', 'gt:0', 'max:99999999'],
            'lines.*.unit_price' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'lines.*.gst' => ['nullable', 'boolean'],
            'paid' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'account_id' => ['nullable', 'integer'],
            'method' => ['nullable', 'in:'.implode(',', Payment::METHODS)],
            'over_limit_ok' => ['nullable', 'boolean'],
            'draft_id' => ['nullable', 'integer'],
        ]);
        $customer = ! empty($data['party_id']) ? Party::query()->pickable()->findOrFail($data['party_id']) : null;
        $lines = $this->lines($data['lines']);
        if ($lines === []) {
            return back()->withInput()->withErrors(['lines' => __('Add at least one line: an item or words, a quantity and a price.')]);
        }
        $draft = ! empty($data['draft_id']) ? Doc::query()->where('kind', 'sale')->where('status', 'draft')->findOrFail($data['draft_id']) : null;
        if ($request->boolean('save_draft')) {
            try {
                $saved = $docs->saveDraft('sale', $customer, $data['date'], $lines, isset($data['due_date']) ? Carbon::parse($data['due_date']) : null, null, $data['note'] ?? null, $draft, $request->user());
            } catch (BooksException $e) {
                return back()->withInput()->withErrors(['lines' => $e->getMessage()]);
            }

            return redirect()->route('seller.business.invoices.index')->with('success', __('Draft saved. Nothing is in your stock or books until you post it.'))->with('draft', $saved->getKey());
        }
        $paid = Num::toInt((string) ($data['paid'] ?? '0'), Num::MONEY);
        $account = Account::query()->where('is_money', true)->find($data['account_id'] ?? 0);
        if (($paid > 0 || $customer === null) && $account === null) {
            return back()->withInput()->withErrors(['account_id' => __('Pick the cash or bank account the money went into.')]);
        }
        try {
            if ($draft !== null) {
                $docs->claimDraft($draft);
            }
            $doc = $docs->sale($customer, $data['date'], $lines, isset($data['due_date']) ? Carbon::parse($data['due_date']) : null, $data['note'] ?? null,
                $account !== null && ($paid > 0 || $customer === null) ? ['paid' => $paid, 'account' => $account, 'method' => $data['method'] ?? 'cash'] : null,
                // Over the credit limit only with the owner's or a manager's yes
                $request->boolean('over_limit_ok') && self::maySayYesOverLimit(), $request->user());
        } catch (CreditLimitException $e) {
            $this->giveBack($docs, $draft);

            return back()->withInput()->withErrors(['over_limit' => $e->getMessage()]);
        } catch (BooksException $e) {
            $this->giveBack($docs, $draft);

            return back()->withInput()->withErrors(['lines' => $e->getMessage()]);
        } catch (\Throwable $e) {
            // Anything else that stopped the post (the database, a lock): the draft is not left claimed for good
            $this->giveBack($docs, $draft);
            throw $e;
        }
        if ($draft !== null) {
            $draft->lines()->delete();
            $draft->delete();
        }

        return redirect()->route('seller.business.invoices.show', $doc)->with('success', __('Invoice :number saved.', ['number' => $doc->number]));
    }

    /** A refused post gives a claimed draft back. */
    protected function giveBack(DocService $docs, ?Doc $draft): void
    {
        if ($draft !== null && $draft->fresh()?->status === 'posting') {
            $docs->claimDraft($draft, false);
        }
    }

    public function show(int $doc, InvoiceReminders $reminders): View|RedirectResponse
    {
        $this->settings();
        $row = Doc::query()->where('kind', 'sale')->with(['lines.item', 'party', 'payments.payment', 'sellerOrder.order.user'])->findOrFail($doc);
        if ($row->status === 'draft') {
            return redirect()->route('seller.business.invoices.create', ['draft' => $row->getKey()]);
        }

        return view('seller.business.selling.show', [
            'doc' => $row,
            'profit' => DocService::profit($row),
            // An online sale is the marketplace's order: its invoice is the order's, and nobody is reminded
            'shareUrl' => $row->isOnline() ? null : $reminders->link($row),
            'whatsApp' => ! $row->isOnline() && $row->party && $row->party->phone && $row->openLaari() > 0 && $row->daysLate() > 0 ? $reminders->whatsApp($row->party, $row, $this->shop()) : null,
        ]);
    }

    /** The invoice to print (the shop's own). */
    public function print(int $doc): View
    {
        $this->settings();

        return $this->document(Doc::query()->where('kind', 'sale')->where('status', '!=', 'draft')->with(['lines', 'party'])->findOrFail($doc), $this->shop(), route('seller.business.invoices.show', $doc));
    }

    /** The invoice opened by its signed link, without an account. */
    public function shared(int $shop, int $doc): View
    {
        $owner = User::query()->findOrFail($shop);
        // Only while the shop's own invoices are readable to it (as the statement link): not once it is closed
        abort_unless(\App\Business\Billing\BusinessAccess::readable($owner, 'selling'), 404);

        return BusinessContext::for($owner, fn () => $this->document(Doc::query()->where('kind', 'sale')->where('status', '!=', 'draft')->with(['lines', 'party'])->findOrFail($doc), $owner, null));
    }

    public function void(Request $request, int $doc, DocService $docs): RedirectResponse
    {
        $this->settings();
        $row = Doc::query()->where('kind', 'sale')->findOrFail($doc);
        if ($row->isOnline()) {
            return back()->withErrors(['void' => __('An online sale follows its order: a cancel or a return changes it by itself.')]);
        }
        $data = $request->validate(['reason' => ['required', 'string', 'max:200']]);
        try {
            $docs->void($row, $data['reason'], $request->user());
        } catch (BooksException $e) {
            return back()->withErrors(['void' => $e->getMessage()]);
        }

        return back()->with('success', __(':number is voided.', ['number' => $row->number]));
    }

    public function getPaid(Request $request, Books $books): View
    {
        $this->settings();
        // iruali's payouts clear what it owes: nothing to receive from it by hand
        $party = Party::query()->pickable()->findOrFail((int) $request->query('party'));

        return view('seller.business.selling.receive', [
            'party' => $party,
            'owed' => $books->partyBalanceIn('receivable', $party),
            'open' => Doc::query()->where('kind', 'sale')->where('party_id', $party->getKey())->where('status', 'posted')->whereColumn('paid', '<', 'total')->orderBy('date')->orderBy('id')->get(),
            'accounts' => $this->moneyAccounts(),
        ]);
    }

    public function storePayment(Request $request, PaymentService $payments): RedirectResponse
    {
        $this->settings();
        $data = $request->validate([
            'party_id' => ['required', 'integer'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'date' => ['required', 'date', 'before_or_equal:today'],
            'account_id' => ['required', 'integer'],
            'method' => ['required', 'in:'.implode(',', Payment::METHODS)],
            'reference' => ['nullable', 'string', 'max:60'],
            'docs' => ['nullable', 'array'],
            'docs.*' => ['integer'],
        ]);
        $party = Party::query()->findOrFail($data['party_id']);
        if ($party->isOnlineSales()) {
            return back()->withInput()->withErrors(['amount' => __('iruali\'s payouts clear what it owes: they are not entered by hand.')]);
        }
        $account = Account::query()->where('is_money', true)->findOrFail($data['account_id']);
        try {
            $payments->record($party, 'in', Num::toInt((string) $data['amount'], Num::MONEY), $data['date'], $account, $data['method'], $data['reference'] ?? null, null, array_values(array_map('intval', $data['docs'] ?? [])), $request->user());
        } catch (BooksException $e) {
            return back()->withInput()->withErrors(['amount' => $e->getMessage()]);
        }

        return redirect()->route('seller.business.owed')->with('success', __('Payment from :name saved.', ['name' => $party->name]));
    }

    public function voidPayment(Request $request, int $payment, PaymentService $payments): RedirectResponse
    {
        $this->settings();
        // A supplier's or customer's payment only: wages and shares are undone on the worker's page
        $row = Payment::query()->where('direction', 'in')->whereNull('against')->findOrFail($payment);
        if (Party::query()->whereKey($row->party_id)->where('system_key', Party::ONLINE_SALES)->exists()) {
            return back()->withErrors(['void' => __('A payment from iruali follows its payout: it cannot be undone.')]);
        }
        try {
            $payments->void($row, $request->user());
        } catch (BooksException $e) {
            return back()->withErrors(['void' => $e->getMessage()]);
        }

        return back()->with('success', __('The payment is undone.'));
    }

    /** Who owes me: each customer who owes the shop, the most overdue first. */
    public function owed(Balances $balances): View
    {
        $settings = $this->settings();
        $rows = $balances->owedByCustomers();

        return view('seller.business.selling.owed', ['rows' => $rows, 'total' => $rows->sum('owed'), 'settings' => $settings]);
    }

    public function remind(int $party, InvoiceReminders $reminders): RedirectResponse
    {
        $this->settings();
        $row = Party::query()->findOrFail($party);
        $problem = $reminders->send($row, $this->shop());

        return $problem === null ? back()->with('success', __('Reminder sent to :name.', ['name' => $row->name])) : back()->with('error', $problem);
    }

    public function autoRemind(Request $request): RedirectResponse
    {
        $settings = $this->settings();
        $settings->forceFill(['auto_remind' => $request->boolean('auto_remind')])->save();

        return back()->with('success', $settings->auto_remind ? __('Customers with overdue invoices will get a reminder each week.') : __('Automatic reminders are off.'));
    }

    /** Whether the signed-in person may agree to a customer going over their credit limit: the owner or a manager. */
    public static function maySayYesOverLimit(): bool
    {
        return in_array(\App\Support\CurrentShop::role(), ['owner', 'manager'], true);
    }

    protected function document(Doc $doc, User $shop, ?string $back): View
    {
        // The shop's and the buyer's details as kept when it was issued (older invoices: as they are now)
        return view('seller.business.selling.document', ['doc' => $doc, 'shop' => $shop, 'details' => $doc->details($shop), 'back' => $back]);
    }

    /** Delete a draft (never posted, so nothing else changes). */
    public function destroyDraft(int $doc, DocService $docs): RedirectResponse
    {
        $this->settings();
        $row = Doc::query()->where('kind', 'sale')->where('status', 'draft')->findOrFail($doc);
        try {
            $docs->deleteDraft($row);
        } catch (BooksException $e) {
            return back()->withErrors(['lines' => $e->getMessage()]);
        }

        return redirect()->route('seller.business.invoices.index')->with('success', __('Draft deleted.'));
    }
}
