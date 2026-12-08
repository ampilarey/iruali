<?php

namespace App\Business\Http\Controllers;

use App\Business\Models\Account;
use App\Business\Models\Asset;
use App\Business\Models\Item;
use App\Business\Models\Party;
use App\Business\Models\Trip;
use App\Business\Models\TripMember;
use App\Business\Services\BooksException;
use App\Business\Services\PaymentService;
use App\Business\Services\TripService;
use App\Business\Support\BusinessContext;
use App\Business\Support\Num;
use App\Models\User;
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
        ]);
    }

    public function storeAsset(Request $request): RedirectResponse
    {
        $this->settings();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'kind' => ['required', 'in:'.implode(',', Asset::KINDS)],
            'plan_asset' => ['required', 'numeric', 'min:0', 'max:1000'],
            'plan_captain' => ['required', 'numeric', 'min:0', 'max:1000'],
            'plan_crew' => ['required', 'numeric', 'min:0', 'max:1000'],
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
            'loss_rule' => ['required', 'in:owner,carry'],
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
        $row = Trip::query()->with(['asset', 'members.party', 'outputs.party', 'expenseRows.account'])->findOrFail($trip);

        return view('seller.business.trips.show', [
            'settings' => $settings,
            'trip' => $row,
            'figures' => $trips->figures($row),
            'workers' => Party::query()->active()->where('is_worker', true)->orderBy('name')->get(),
            'items' => Item::query()->active()->where('tracks_stock', true)->orderBy('name')->get(),
            'buyers' => Party::query()->active()->where('is_customer', true)->orderBy('name')->get(),
            'categories' => Account::query()->where('type', 'expense')->whereNotIn('key', ['cogs', 'stock_change', 'shares'])->where('archived', false)->orderBy('sort')->get(),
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
            'units' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'remove' => ['nullable', 'integer'],
            'asset_units' => ['nullable', 'numeric', 'min:0', 'max:1000'],
        ]);

        return $this->done(function () use ($trips, $row, $data) {
            if (! empty($data['remove'])) {
                $trips->removeMember($row, TripMember::query()->where('trip_id', $row->getKey())->findOrFail($data['remove']));
            } elseif (isset($data['asset_units'])) {
                $trips->setAssetUnits($row, (string) $data['asset_units']);
            } else {
                $trips->setMember($row, Party::query()->findOrFail($data['party_id'] ?? 0), (string) ($data['role'] ?? 'crew'), isset($data['units']) ? (string) $data['units'] : null);
            }
        });
    }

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
        $category = Account::query()->where('type', 'expense')->findOrFail($data['account_id']);
        $paidFrom = ! empty($data['paid_from_id']) ? Account::query()->where('is_money', true)->find($data['paid_from_id']) : null;
        $party = ! empty($data['party_id']) ? Party::query()->find($data['party_id']) : null;

        return $this->done(fn () => $trips->expense($row, $category, Num::toInt((string) $data['amount'], Num::MONEY), $data['date'], $paidFrom, $party, $data['note'] ?? null, $request->user()));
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
        $item = ! empty($data['item_id']) ? Item::query()->find($data['item_id']) : null;
        $buyer = ! empty($data['party_id']) ? Party::query()->find($data['party_id']) : null;

        return $this->done(fn () => $trips->output($row, $item, (string) ($data['description'] ?? ''), Num::toInt((string) $data['quantity'], Num::QUANTITY), Num::toInt((string) $data['price'], Num::MONEY), $data['destination'], $buyer, $request->user()));
    }

    /** Settling: the owner only (staff roles never settle a trip, part 11). */
    public function settle(Request $request, int $trip, TripService $trips): RedirectResponse
    {
        $this->settings();
        abort_unless($request->user()?->is($this->shop()), 403);

        return $this->done(fn () => $trips->settle(Trip::query()->findOrFail($trip), $request->user()), __('Settled. The shares are booked as owed.'));
    }

    public function payShare(Request $request, int $trip, PaymentService $payments): RedirectResponse
    {
        $this->settings();
        Trip::query()->findOrFail($trip);
        $data = $request->validate([
            'party_id' => ['required', 'integer'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'account_id' => ['required', 'integer'],
            'date' => ['required', 'date', 'before_or_equal:today'],
        ]);
        $party = Party::query()->findOrFail($data['party_id']);
        $account = Account::query()->where('is_money', true)->findOrFail($data['account_id']);

        return $this->done(fn () => $payments->record($party, 'out', Num::toInt((string) $data['amount'], Num::MONEY), $data['date'], $account, 'cash', null, __('Share'), [], $request->user(), 'shares_owed'), __('Payment to :name saved.', ['name' => $party->name]));
    }

    /** The settlement sheet to print (the shop's own). */
    public function sheet(int $trip, TripService $trips): View
    {
        $settings = $this->settings();

        return $this->document(Trip::query()->with(['asset', 'members.party', 'outputs', 'expenseRows.account'])->findOrFail($trip), $this->shop(), $settings->word('trip'), $trips, route('seller.business.trips.show', $trip));
    }

    /** The settlement sheet by its signed link, for the crew, without an account. */
    public function shared(int $shop, int $trip, TripService $trips): View
    {
        $owner = User::query()->findOrFail($shop);

        return BusinessContext::for($owner, fn () => $this->document(Trip::query()->with(['asset', 'members.party', 'outputs', 'expenseRows.account'])->findOrFail($trip), $owner, (string) \App\Business\Models\Setting::current()?->word('trip'), $trips, null));
    }

    protected function document(Trip $trip, User $shop, string $word, TripService $trips, ?string $back): View
    {
        return view('seller.business.trips.sheet', ['trip' => $trip, 'shop' => $shop, 'word' => $word, 'figures' => $trips->figures($trip), 'back' => $back]);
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
