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
use App\Business\Services\DocService;
use App\Business\Services\PaymentService;
use App\Business\Support\Num;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

/** Business tools → Buying (docs/BUSINESS_TOOLS_BUILD.md, part 4): purchases, paying suppliers, what I owe. */
class BuyingController extends BusinessController
{
    public function index(Request $request): View
    {
        $this->settings();
        $docs = Doc::query()->where('kind', 'purchase')->with('party')
            ->when($request->query('party'), fn ($q, $party) => $q->where('party_id', (int) $party))
            ->when($request->boolean('open'), fn ($q) => $q->where('status', 'posted')->whereColumn('paid', '<', 'total'))
            ->latest('date')->latest('id')->paginate(30)->withQueryString();

        return view('seller.business.buying.index', ['docs' => $docs]);
    }

    public function create(Request $request): View
    {
        $this->settings();
        // A saved draft opens in the same form, to finish and post or save again
        $draft = $request->query('draft') ? Doc::query()->where('kind', 'purchase')->where('status', 'draft')->findOrFail((int) $request->query('draft')) : null;
        $prefill = $draft !== null ? DocService::draftLines($draft) : [];

        return view('seller.business.buying.form', [
            'draft' => $draft,
            'prefill' => $prefill,
            'suppliers' => Party::query()->active()->pickable()->where('is_supplier', true)->orderBy('name')->get(),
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
            'party_id' => ['required', 'integer'],
            'date' => ['required', 'date', 'before_or_equal:today'],
            'due_date' => ['nullable', 'date', 'after_or_equal:date'],
            'supplier_ref' => ['nullable', 'string', 'max:60'],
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
            'draft_id' => ['nullable', 'integer'],
        ]);
        $supplier = Party::query()->pickable()->findOrFail($data['party_id']);
        $lines = $this->lines($data['lines']);
        if ($lines === []) {
            return back()->withInput()->withErrors(['lines' => __('Add at least one line: an item or words, a quantity and a price.')]);
        }
        $draft = ! empty($data['draft_id']) ? Doc::query()->where('kind', 'purchase')->where('status', 'draft')->findOrFail($data['draft_id']) : null;
        if ($request->boolean('save_draft')) {
            try {
                $saved = $docs->saveDraft('purchase', $supplier, $data['date'], $lines, isset($data['due_date']) ? Carbon::parse($data['due_date']) : null, $data['supplier_ref'] ?? null, $data['note'] ?? null, $draft, $request->user());
            } catch (BooksException $e) {
                return back()->withInput()->withErrors(['lines' => $e->getMessage()]);
            }

            return redirect()->route('seller.business.purchases.index')->with('success', __('Draft saved. Nothing is in your stock or books until you post it.'))->with('draft', $saved->getKey());
        }
        $paid = Num::toInt((string) ($data['paid'] ?? '0'), Num::MONEY);
        $account = $paid > 0 ? Account::query()->where('is_money', true)->find($data['account_id'] ?? 0) : null;
        if ($paid > 0 && $account === null) {
            return back()->withInput()->withErrors(['account_id' => __('Pick the cash or bank account it was paid from.')]);
        }
        try {
            if ($draft !== null) {
                $docs->claimDraft($draft);
            }
            $doc = $docs->purchase($supplier, $data['date'], $lines, isset($data['due_date']) ? Carbon::parse($data['due_date']) : null, $data['supplier_ref'] ?? null, $data['note'] ?? null,
                $account ? ['paid' => $paid, 'account' => $account, 'method' => $data['method'] ?? 'cash'] : null, $request->user());
        } catch (BooksException $e) {
            if ($draft !== null && $draft->fresh()?->status === 'posting') {
                $docs->claimDraft($draft, false);
            }

            return back()->withInput()->withErrors(['lines' => $e->getMessage()]);
        } catch (\Throwable $e) {
            // Anything else that stopped the post (the database, a lock): the draft is not left claimed for good
            if ($draft !== null && $draft->fresh()?->status === 'posting') {
                $docs->claimDraft($draft, false);
            }
            throw $e;
        }
        if ($draft !== null) {
            $draft->lines()->delete();
            $draft->delete();
        }

        return redirect()->route('seller.business.purchases.show', $doc)->with('success', __('Purchase :number saved.', ['number' => $doc->number]));
    }

    public function show(int $doc, Books $books): View|RedirectResponse
    {
        $this->settings();
        $row = Doc::query()->where('kind', 'purchase')->with(['lines.item', 'party', 'payments.payment'])->findOrFail($doc);
        if ($row->status === 'draft') {
            return redirect()->route('seller.business.purchases.create', ['draft' => $row->getKey()]);
        }

        return view('seller.business.buying.show', ['doc' => $row, 'balance' => $row->party ? $books->partyBalanceIn('payable', $row->party) : 0]);
    }

    public function void(Request $request, int $doc, DocService $docs): RedirectResponse
    {
        $this->settings();
        $row = Doc::query()->where('kind', 'purchase')->findOrFail($doc);
        $data = $request->validate(['reason' => ['required', 'string', 'max:200']]);
        try {
            $docs->void($row, $data['reason'], $request->user());
        } catch (BooksException $e) {
            return back()->withErrors(['void' => $e->getMessage()]);
        }

        return back()->with('success', __(':number is voided.', ['number' => $row->number]));
    }

    public function pay(Request $request, Books $books): View
    {
        $this->settings();
        $party = Party::query()->pickable()->findOrFail((int) $request->query('party')); // iruali's payouts clear it, not payments

        return view('seller.business.buying.pay', [
            'party' => $party,
            'owed' => -$books->partyBalanceIn('payable', $party),
            'open' => Doc::query()->where('kind', 'purchase')->where('party_id', $party->getKey())->where('status', 'posted')->whereColumn('paid', '<', 'total')->orderBy('date')->orderBy('id')->get(),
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
            $payments->record($party, 'out', Num::toInt((string) $data['amount'], Num::MONEY), $data['date'], $account, $data['method'], $data['reference'] ?? null, null, array_values(array_map('intval', $data['docs'] ?? [])), $request->user());
        } catch (BooksException $e) {
            return back()->withInput()->withErrors(['amount' => $e->getMessage()]);
        }

        return redirect()->route('seller.business.owe')->with('success', __('Payment to :name saved.', ['name' => $party->name]));
    }

    public function voidPayment(Request $request, int $payment, PaymentService $payments): RedirectResponse
    {
        $this->settings();
        // A supplier's or customer's payment only: wages and shares are undone on the worker's page
        $row = Payment::query()->where('direction', 'out')->whereNull('against')->findOrFail($payment);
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

    /** What I owe: each supplier the shop owes, the most overdue first. */
    public function owe(Balances $balances): View
    {
        $this->settings();
        $rows = $balances->owedToSuppliers();

        return view('seller.business.buying.owe', ['rows' => $rows, 'total' => $rows->sum('owed'), 'credits' => $balances->supplierCredits()]);
    }

    /** Delete a draft (never posted, so nothing else changes). */
    public function destroyDraft(int $doc, DocService $docs): RedirectResponse
    {
        $this->settings();
        $row = Doc::query()->where('kind', 'purchase')->where('status', 'draft')->findOrFail($doc);
        try {
            $docs->deleteDraft($row);
        } catch (BooksException $e) {
            return back()->withErrors(['lines' => $e->getMessage()]);
        }

        return redirect()->route('seller.business.purchases.index')->with('success', __('Draft deleted.'));
    }
}
