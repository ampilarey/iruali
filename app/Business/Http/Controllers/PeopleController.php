<?php

namespace App\Business\Http\Controllers;

use App\Business\Models\Entry;
use App\Business\Models\Party;
use App\Business\Services\Books;
use App\Business\Services\BooksException;
use App\Business\Support\BusinessContext;
use App\Business\Support\Num;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;
use Illuminate\View\View;

/**
 * Business tools → People (docs/BUSINESS_TOOLS_BUILD.md, part 2): suppliers, customers and workers in
 * one list; each person's page shows what they owe or are owed, a dated statement that prints and is
 * shared by a signed link, and their opening balance (what was owed before Business tools).
 */
class PeopleController extends BusinessController
{
    public function index(Request $request, Books $books): View
    {
        $this->settings();
        $search = trim((string) $request->query('q', ''));
        $role = in_array($request->query('role'), ['supplier', 'customer', 'worker'], true) ? (string) $request->query('role') : null;
        $archived = $request->boolean('archived');

        $people = Party::query()
            ->where('archived', $archived)
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', '%'.$search.'%')->orWhere('phone', 'like', '%'.$search.'%')))
            ->when($role, fn ($q, $role) => $q->where('is_'.$role, true))
            ->orderBy('name')->paginate(30)->withQueryString();
        $balances = $people->getCollection()->mapWithKeys(fn (Party $party) => [$party->getKey() => $books->partyBalance($party)]);

        return view('seller.business.people.index', compact('people', 'balances', 'search', 'role', 'archived'));
    }

    public function create(): View
    {
        $this->settings();

        return view('seller.business.people.form', ['party' => new Party(['is_customer' => true])]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->settings();
        $party = Party::query()->create($this->validated($request));

        return redirect()->route('seller.business.people.show', $party)->with('success', __(':name was added.', ['name' => $party->name]));
    }

    public function show(Request $request, int $party, Books $books): View
    {
        $settings = $this->settings();
        $person = Party::query()->findOrFail($party);
        [$from, $to] = $this->period($request);

        return view('seller.business.people.show', [
            'party' => $person,
            'settings' => $settings,
            'balance' => $books->partyBalance($person),
            'statement' => $books->statement($person, $from, $to),
            'from' => $from,
            'to' => $to,
            'openings' => Entry::query()->where('source_type', 'opening')->where('source_id', $person->getKey())->whereNull('reverses_id')->orderBy('date')->get(),
            'shareUrl' => URL::temporarySignedRoute('business.statement.shared', now()->addDays(30), ['shop' => $this->shop()->id, 'party' => $person->getKey(), 'from' => $from->toDateString(), 'to' => $to->toDateString()]),
        ]);
    }

    public function edit(int $party): View
    {
        $this->settings();

        return view('seller.business.people.form', ['party' => Party::query()->findOrFail($party)]);
    }

    public function update(Request $request, int $party): RedirectResponse
    {
        $this->settings();
        $person = Party::query()->findOrFail($party);
        $person->fill($this->validated($request))->save();

        return redirect()->route('seller.business.people.show', $person)->with('success', __('Saved.'));
    }

    public function archive(int $party): RedirectResponse
    {
        $this->settings();
        $person = Party::query()->findOrFail($party);
        $person->forceFill(['archived' => ! $person->archived])->save();

        return back()->with('success', $person->archived ? __(':name was archived. Their records are kept.', ['name' => $person->name]) : __(':name is back in the list.', ['name' => $person->name]));
    }

    /**
     * What was owed before Business tools: "they owe you" goes to what customers owe, "you owe them" to
     * what is owed to suppliers (or wages owed, for a worker only), against the owner's money.
     */
    public function opening(Request $request, int $party, Books $books): RedirectResponse
    {
        $this->settings();
        $person = Party::query()->findOrFail($party);
        $data = $request->validate([
            'direction' => ['required', 'in:they_owe,we_owe'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'date' => ['required', 'date', 'before_or_equal:today'],
        ]);
        $amount = Num::toInt((string) $data['amount'], Num::MONEY);
        $owedTo = $person->is_worker && ! $person->is_supplier ? 'wages_owed' : 'payable';
        $lines = $data['direction'] === 'they_owe'
            ? [['account' => 'receivable', 'party' => $person, 'debit' => $amount], ['account' => 'owner', 'credit' => $amount]]
            : [['account' => 'owner', 'debit' => $amount], ['account' => $owedTo, 'party' => $person, 'credit' => $amount]];

        try {
            $books->post($data['date'], __('Opening balance: :name', ['name' => $person->name]), $lines, 'opening', $person->getKey(), $request->user());
        } catch (BooksException $e) {
            return back()->withInput()->withErrors(['amount' => $e->getMessage()]);
        }

        return back()->with('success', __('Opening balance saved.'));
    }

    public function undoOpening(Request $request, int $party, int $entry, Books $books): RedirectResponse
    {
        $this->settings();
        $person = Party::query()->findOrFail($party);
        $opening = Entry::query()->where('source_type', 'opening')->where('source_id', $person->getKey())->findOrFail($entry);
        try {
            $books->reverse($opening, null, $request->user());
        } catch (BooksException $e) {
            return back()->withErrors(['amount' => $e->getMessage()]);
        }

        return back()->with('success', __('Opening balance undone.'));
    }

    /** The statement to print, for the shop. */
    public function statement(Request $request, int $party, Books $books): View
    {
        $this->settings();
        $person = Party::query()->findOrFail($party);
        [$from, $to] = $this->period($request);

        return view('seller.business.people.statement', ['party' => $person, 'shop' => $this->shop(), 'statement' => $books->statement($person, $from, $to), 'from' => $from, 'to' => $to, 'back' => route('seller.business.people.show', $person)]);
    }

    /** The statement shared by its signed link (no sign-in): read for the shop in the link. */
    public function shared(Request $request, int $shop, int $party, Books $books): View
    {
        $owner = User::query()->findOrFail($shop);
        [$from, $to] = $this->period($request);

        return BusinessContext::for($owner, function () use ($owner, $party, $books, $from, $to) {
            $person = Party::query()->findOrFail($party);

            return view('seller.business.people.statement', ['party' => $person, 'shop' => $owner, 'statement' => $books->statement($person, $from, $to), 'from' => $from, 'to' => $to, 'back' => null]);
        });
    }

    /** A link for the person to see what is about them in their own iruali account (their pay, their bills). */
    public function accountLink(int $party, \App\Business\Services\AccountLinks $links): RedirectResponse
    {
        $this->settings();
        $person = Party::query()->findOrFail($party);
        try {
            $url = $links->inviteUrl($person);
        } catch (\App\Business\Services\BooksException $e) {
            return back()->withErrors(['account_link' => $e->getMessage()]);
        }

        return back()->with('account_link', $url)->with('success', __('Send :name this link. They open it signed in to their own iruali account.', ['name' => $person->name]));
    }

    /** Take the person's iruali account off them (linked by mistake, or to send a new link). */
    public function accountUnlink(int $party, \App\Business\Services\AccountLinks $links): RedirectResponse
    {
        $this->settings();
        $person = Party::query()->findOrFail($party);
        $links->unlink($person);

        return back()->with('success', __(':name is unlinked: they no longer see anything from your shop.', ['name' => $person->name]));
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

    /** @return array<string, mixed> */
    protected function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'phone' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:255'],
            'id_number' => ['nullable', 'string', 'max:60'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'terms_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'credit_limit' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
        ]);
        foreach (['is_supplier', 'is_customer', 'is_worker'] as $flag) {
            $data[$flag] = $request->boolean($flag);
        }

        return $data;
    }
}
