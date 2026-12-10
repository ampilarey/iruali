<?php

namespace App\Business\Http\Controllers;

use App\Business\Models\Account;
use App\Business\Models\Asset;
use App\Business\Models\Expense;
use App\Business\Models\Item;
use App\Business\Models\Party;
use App\Business\Models\Trip;
use App\Business\Models\TripMember;
use App\Business\Models\TripOutput;
use App\Business\Services\BooksException;
use App\Business\Services\PaymentService;
use App\Business\Services\TripService;
use App\Business\Support\BusinessContext;
use App\Business\Support\Num;
use App\Models\User;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\View\View;

/** Business tools → Trips and shares (docs/BUSINESS_TOOLS_BUILD.md, part 8). Words follow the kind of business. */
class TripsController extends BusinessController
{
    public function index(): View
    {
        $settings = $this->settings();

        return view('seller.business.trips.index', [
            'settings' => $settings,
            'trips' => Trip::query()->with('asset')->latest('started_on')->latest('id')->paginate(30),
            'assets' => Asset::query()->active()->orderBy('name')->get(),
            'workers' => Party::query()->active()->where('is_worker', true)->orderBy('name')->get(),
            'isOwner' => (bool) request()->user()?->is($this->shop()),
        ]);
    }

    public function storeAsset(Request $request): RedirectResponse
    {
        $this->settings();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'kind' => ['required', 'in:'.implode(',', Asset::KINDS)],
            'plan_asset' => ['required', 'numeric', 'decimal:0,3', 'min:0', 'max:1000'],
            'plan_captain' => ['required', 'numeric', 'decimal:0,3', 'min:0', 'max:1000'],
            'plan_crew' => ['required', 'numeric', 'decimal:0,3', 'min:0', 'max:1000'],
        ]);
        Asset::query()->create(['name' => $data['name'], 'kind' => $data['kind'], 'share_plan' => ['asset' => $data['plan_asset'], 'captain' => $data['plan_captain'], 'crew' => $data['plan_crew']]]);

        return back()->with('success', __('Saved.'));
    }

    public function store(Request $request, TripService $trips): RedirectResponse
    {
        $this->settings();
        $data = $request->validate([
            'asset_id' => ['required', 'integer'],
            'name' => ['required', 'string', 'max:100'],
            'started_on' => ['required', 'date', 'before_or_equal:today'],
            'loss_rule' => ['required', 'in:'.implode(',', TripService::LOSS_RULES)],
            'owner_cut_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'workers' => ['nullable', 'array'],
            'workers.*' => ['nullable', 'in:captain,crew'],
        ]);
        $asset = Asset::query()->findOrFail($data['asset_id']);
        $workers = array_filter((array) ($data['workers'] ?? []));
        if (Party::query()->whereIn('id', array_keys($workers))->count() !== count($workers)) {
            abort(404);
        }
        $trip = $trips->start($asset, $data['name'], $data['started_on'], $workers, $data['loss_rule'], isset($data['owner_cut_pct']) ? (float) $data['owner_cut_pct'] : null, $request->user());

        return redirect()->route('seller.business.trips.show', $trip);
    }

    public function show(int $trip, TripService $trips): View
    {
        $settings = $this->settings();
        $row = Trip::query()->with(['asset', 'members.party', 'outputs.party', 'outputs.doc', 'expenseRows.account'])->findOrFail($trip);
        $figures = $trips->figures($row);

        return view('seller.business.trips.show', [
            'settings' => $settings,
            'trip' => $row,
            'figures' => $figures,
            'fingerprint' => TripService::fingerprint($figures),
            'canSell' => $trips->canSell(),
            'isOwner' => (bool) request()->user()?->is($this->shop()),
            'workers' => Party::query()->active()->where('is_worker', true)->orderBy('name')->get(),
            'items' => Item::query()->active()->where('tracks_stock', true)->orderBy('name')->get(),
            'buyers' => Party::query()->active()->pickable()->where('is_customer', true)->orderBy('name')->get(),
            'categories' => Account::query()->spendable()->orderBy('sort')->get(),
            'accounts' => $this->moneyAccounts(),
            'owed' => $row->members->filter(fn (TripMember $m) => $m->party !== null)->mapWithKeys(fn (TripMember $m) => [$m->party_id => $trips->sharesOwed($m->party)])->all(),
            'shareUrl' => URL::temporarySignedRoute('business.trip.shared', now()->addDays(60), ['shop' => $this->shop()->id, 'trip' => $row->getKey()]),
        ]);
    }

    public function member(Request $request, int $trip, TripService $trips): RedirectResponse
    {
        $this->settings();
        $row = Trip::query()->findOrFail($trip);
        $data = $request->validate([
            'party_id' => ['nullable', 'integer'],
            'role' => ['nullable', 'string', 'max:30'],
            'units' => ['nullable', 'numeric', 'decimal:0,3', 'min:0', 'max:1000'],
            'remove' => ['nullable', 'integer'],
            'asset_units' => ['nullable', 'numeric', 'decimal:0,3', 'min:0', 'max:1000'],
        ]);

        return $this->done(function () use ($trips, $row, $data) {
            if (! empty($data['remove'])) {
                $trips->removeMember($row, TripMember::query()->where('trip_id', $row->getKey())->findOrFail($data['remove']));
            } elseif (isset($data['asset_units'])) {
                $trips->setAssetUnits($row, (string) $data['asset_units']);
            } else {
                $trips->setMember($row, Party::query()->pickable()->findOrFail($data['party_id'] ?? 0), (string) ($data['role'] ?? 'crew'), isset($data['units']) ? (string) $data['units'] : null);
            }
        });
    }

    /** While it is open: what happens to a loss, and the owner's cut, for this trip. */
    public function terms(Request $request, int $trip, TripService $trips): RedirectResponse
    {
        $this->settings();
        $row = Trip::query()->findOrFail($trip);
        $data = $request->validate([
            'loss_rule' => ['required', 'in:'.implode(',', TripService::LOSS_RULES)],
            'owner_cut_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ]);

        return $this->done(fn () => $trips->setTerms($row, $data['loss_rule'], isset($data['owner_cut_pct']) ? (float) $data['owner_cut_pct'] : null));
    }

    /** A trip expense: part of trips, so it is taken whatever the state of the `money` feature. */
    public function expense(Request $request, int $trip, TripService $trips): RedirectResponse
    {
        $this->settings();
        $row = Trip::query()->findOrFail($trip);
        $data = $request->validate([
            'account_id' => ['required', 'integer'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'date' => ['required', 'date', 'before_or_equal:today'],
            'paid_from_id' => ['nullable', 'integer'],
            'party_id' => ['nullable', 'integer'],
            'note' => ['nullable', 'string', 'max:300'],
        ]);
        // Each id must be one of the shop's: another shop's is refused, never quietly dropped
        $category = Account::query()->where('type', 'expense')->findOrFail($data['account_id']);
        $paidFrom = ! empty($data['paid_from_id']) ? Account::query()->where('is_money', true)->findOrFail($data['paid_from_id']) : null;
        $party = ! empty($data['party_id']) ? Party::query()->pickable()->findOrFail($data['party_id']) : null;

        return $this->done(fn () => $trips->expense($row, $category, Num::toInt((string) $data['amount'], Num::MONEY), $data['date'], $paidFrom, $party, $data['note'] ?? null, $request->user()));
    }

    /** Undo a trip expense while the trip is open (works without the `money` feature). */
    public function undoExpense(Request $request, int $trip, int $expense, TripService $trips): RedirectResponse
    {
        $this->settings();
        $row = Trip::query()->findOrFail($trip);
        $line = Expense::query()->where('trip_id', $row->getKey())->findOrFail($expense);

        return $this->done(fn () => $trips->undoExpense($row, $line, $request->user()), __('Undone.'));
    }

    public function output(Request $request, int $trip, TripService $trips): RedirectResponse
    {
        $this->settings();
        $row = Trip::query()->findOrFail($trip);
        $data = $request->validate([
            'destination' => ['required', 'in:stock,sold'],
            'item_id' => ['nullable', 'integer'],
            'description' => ['nullable', 'string', 'max:200'],
            'quantity' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'price' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'party_id' => ['nullable', 'integer'],
        ]);
        $item = ! empty($data['item_id']) ? Item::query()->findOrFail($data['item_id']) : null;
        $buyer = ! empty($data['party_id']) ? Party::query()->pickable()->findOrFail($data['party_id']) : null;

        return $this->done(fn () => $trips->output($row, $item, (string) ($data['description'] ?? ''), Num::toInt((string) $data['quantity'], Num::QUANTITY), Num::toInt((string) $data['price'], Num::MONEY), $data['destination'], $buyer, $request->user()));
    }

    /** Remove a wrong line while the trip is open: its stock and income are reversed, or its invoice voided. */
    public function voidOutput(Request $request, int $trip, int $output, TripService $trips): RedirectResponse
    {
        $this->settings();
        $row = Trip::query()->findOrFail($trip);
        $line = TripOutput::query()->where('trip_id', $row->getKey())->findOrFail($output);

        return $this->done(fn () => $trips->voidOutput($row, $line, $request->user()), __('Removed.'));
    }

    /** Settling: the owner only (staff roles never settle a trip, part 11), on the figures the page showed. */
    public function settle(Request $request, int $trip, TripService $trips): RedirectResponse
    {
        $this->settings();
        abort_unless($request->user()?->is($this->shop()), 403);
        $expect = $request->filled('expect') ? (string) $request->input('expect') : null;

        return $this->done(fn () => $trips->settle(Trip::query()->findOrFail($trip), $request->user(), $expect), __('Settled. The shares are booked as owed.'));
    }

    /** Undo a wrong settlement: the owner only, and only while no share it booked has been paid. */
    public function unsettle(Request $request, int $trip, TripService $trips): RedirectResponse
    {
        $this->settings();
        abort_unless($request->user()?->is($this->shop()), 403);

        return $this->done(fn () => $trips->unsettle(Trip::query()->findOrFail($trip), $request->user()), __('The settlement is undone. Correct it and settle again.'));
    }

    /** Void an open trip started by mistake, with nothing posted on it. */
    public function void(int $trip, TripService $trips): RedirectResponse
    {
        $settings = $this->settings();
        $row = Trip::query()->findOrFail($trip);

        return $this->done(fn () => $trips->void($row), __(':trip voided.', ['trip' => __($settings->word('trip'))]));
    }

    /** Paying shares: to someone on this trip, or owed shares; paying more than is owed is said plainly. */
    public function payShare(Request $request, int $trip, PaymentService $payments, TripService $trips): RedirectResponse
    {
        $settings = $this->settings();
        $row = Trip::query()->findOrFail($trip);
        $data = $request->validate([
            'party_id' => ['required', 'integer'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'account_id' => ['required', 'integer'],
            'date' => ['required', 'date', 'before_or_equal:today'],
        ]);
        $party = Party::query()->findOrFail($data['party_id']);
        $account = Account::query()->where('is_money', true)->findOrFail($data['account_id']);
        $owed = $trips->sharesOwed($party);
        if ($owed <= 0 && TripMember::query()->where('trip_id', $row->getKey())->where('party_id', $party->getKey())->doesntExist()) {
            return back()->withInput()->withErrors(['trip' => __(':name is not on this :trip and is owed no shares.', ['name' => $party->name, 'trip' => mb_strtolower(__($settings->word('trip')))])]);
        }
        $amount = Num::toInt((string) $data['amount'], Num::MONEY);
        $left = $owed - $amount;
        $message = $left < 0
            ? __('Saved. More than was owed: :name now owes :amount back.', ['name' => $party->name, 'amount' => Money::format(-$left / 100)])
            : __('Payment to :name saved.', ['name' => $party->name]);

        return $this->done(fn () => $payments->record($party, 'out', $amount, $data['date'], $account, 'cash', null, __('Share'), [], $request->user(), 'shares_owed'), $message);
    }

    /** The settlement sheet to print (the shop's own). */
    public function sheet(int $trip, TripService $trips): View
    {
        $settings = $this->settings();

        return $this->document(Trip::query()->with(['asset', 'members.party', 'countedOutputs', 'expenseRows.account'])->findOrFail($trip), $this->shop(), $settings, $trips, route('seller.business.trips.show', $trip));
    }

    /** The settlement sheet by its signed link, for the crew, without an account. */
    public function shared(int $shop, int $trip, TripService $trips): View
    {
        $owner = User::query()->findOrFail($shop);
        // Only while the shop's trips are readable to it (as the statement link): not once it is closed
        abort_unless(\App\Business\Billing\BusinessAccess::readable($owner, 'trips'), 404);

        return BusinessContext::for($owner, fn () => $this->document(Trip::query()->with(['asset', 'members.party', 'countedOutputs', 'expenseRows.account'])->findOrFail($trip), $owner, \App\Business\Models\Setting::current() ?? new \App\Business\Models\Setting(['kind' => 'other']), $trips, null));
    }

    protected function document(Trip $trip, User $shop, \App\Business\Models\Setting $settings, TripService $trips, ?string $back): View
    {
        return view('seller.business.trips.sheet', ['trip' => $trip, 'shop' => $shop, 'settings' => $settings, 'word' => $settings->word('trip'), 'figures' => $trips->figures($trip), 'back' => $back]);
    }

    protected function done(\Closure $action, ?string $message = null): RedirectResponse
    {
        try {
            $action();
        } catch (BooksException $e) {
            return back()->withInput()->withErrors(['trip' => $e->getMessage()]);
        }

        return back()->with('success', $message ?? __('Saved.'));
    }
}
