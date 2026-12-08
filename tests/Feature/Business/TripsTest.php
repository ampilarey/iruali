<?php

namespace Tests\Feature\Business;

use App\Business\Billing\ShopFeature;
use App\Business\Models\Asset;
use App\Business\Models\Item;
use App\Business\Models\Party;
use App\Business\Models\Setting;
use App\Business\Models\Trip;
use App\Business\Models\TripMember;
use App\Business\Services\Books;
use App\Business\Services\BooksCheck;
use App\Business\Services\BooksException;
use App\Business\Services\PaymentService;
use App\Business\Services\TripService;
use App\Business\Support\BusinessContext;
use App\Business\Support\Num;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Concerns\ActsAsShopStaff;
use Tests\TestCase;

/**
 * Business tools → Trips and shares (docs/BUSINESS_TOOLS_BUILD.md, part 8): equal and weighted shares,
 * an owner's cut, a loss under each rule, rounding that adds up to the profit exactly, a member changed
 * before settlement, a settled trip refusing changes, and the farm's words.
 */
class TripsTest extends TestCase
{
    use ActsAsShopStaff, RefreshDatabase;

    protected User $shop;

    protected Books $books;

    protected TripService $trips;

    protected Asset $boat;

    protected Item $tuna;

    /** @var array<string, Party> */
    protected array $crew = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-15 10:00:00');
        $this->shop = $this->staffedShop('Catch N Go');
        foreach (['stock', 'selling', 'money', 'trips'] as $feature) {
            ShopFeature::updateOrCreate(['shop_id' => $this->shop->id, 'feature' => $feature], ['state' => 'on', 'billing_from' => now()->toDateString()]);
        }
        BusinessContext::set($this->shop);
        Setting::query()->create(['kind' => 'fishing']);
        $this->books = app(Books::class);
        $this->books->ensureAccounts();
        $this->trips = app(TripService::class);
        $this->boat = Asset::query()->create(['name' => 'Dhoni Hiyala', 'kind' => 'boat', 'share_plan' => ['asset' => 2, 'captain' => 2, 'crew' => 1]]);
        $this->tuna = Item::query()->create(['name' => 'Skipjack', 'unit' => 'kg', 'kind' => 'goods']);
        foreach (['Hassan' => 'captain', 'Ali' => 'crew', 'Moosa' => 'crew'] as $name => $role) {
            $this->crew[$name] = Party::query()->create(['name' => $name, 'is_worker' => true]);
        }
    }

    protected function tearDown(): void
    {
        BusinessContext::clear();
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function trip(?array $workers = null, ?string $lossRule = null, ?float $cut = null): Trip
    {
        $workers ??= [$this->crew['Hassan']->id => 'captain', $this->crew['Ali']->id => 'crew', $this->crew['Moosa']->id => 'crew'];

        return $this->trips->start($this->boat, 'Trip '.Trip::query()->count() + 1, today(), $workers, $lossRule, $cut);
    }

    /** Catch into stock worth $income laari, and fuel of $expense laari paid in cash. */
    protected function sail(Trip $trip, int $income, int $expense): void
    {
        $this->trips->output($trip, $this->tuna, '', 1000, $income, 'stock');
        if ($expense > 0) {
            $this->trips->expense($trip, $this->books->account('expense.fuel'), $expense, today(), $this->books->account('cash'));
        }
    }

    /** @return array<string, int> name => share, the asset under "boat" */
    protected function shares(Trip $trip): array
    {
        $out = [];
        foreach ($this->trips->figures($trip)['shares'] as $memberId => $amount) {
            $member = TripMember::query()->with('party')->findOrFail($memberId);
            $out[$member->party?->name ?? 'boat'] = $amount;
        }

        return $out;
    }

    public function test_weighted_shares_from_the_boats_plan(): void
    {
        $trip = $this->trip();
        $this->sail($trip, 1200000, 200000); // 12,000 in, 2,000 fuel: 10,000 profit over 6 units
        // Workers' shares rounded down (3,333.33, 1,666.66, 1,666.66); the boat takes the rest, 3,333.35
        $this->assertSame(['boat' => 333335, 'Hassan' => 333333, 'Ali' => 166666, 'Moosa' => 166666], $this->shares($trip));
        $this->assertSame(1000000, array_sum($this->shares($trip)));
    }

    public function test_equal_shares_and_rounding_add_up_to_the_profit_exactly(): void
    {
        $trip = $this->trip();
        foreach ($trip->members as $member) {
            $member->party_id === null ? $this->trips->setAssetUnits($trip, '1') : $this->trips->setMember($trip, $member->party, $member->role, '1');
        }
        $this->sail($trip, 100001, 0); // 1,000.01 over 4 equal units
        $shares = $this->shares($trip->refresh());
        $this->assertSame(25000, $shares['Hassan']);
        $this->assertSame(25000, $shares['Ali']);
        $this->assertSame(25001, $shares['boat']); // the rounding left over goes to the asset
        $this->assertSame(100001, array_sum($shares));
    }

    public function test_an_owners_cut_comes_off_first_and_settling_books_the_workers_shares(): void
    {
        $trip = $this->trip(null, null, 10.0);
        $this->sail($trip, 700000, 100000); // 6,000 profit; cut 600; 5,400 over 6 units
        $figures = $this->trips->figures($trip);
        $this->assertSame(60000, $figures['owner_cut']);
        $this->assertSame(540000, $figures['to_share']);
        $this->trips->settle($trip);
        $this->assertSame(180000, $this->trips->sharesOwed($this->crew['Hassan']));
        $this->assertSame(90000, $this->trips->sharesOwed($this->crew['Ali']));
        $this->assertSame(360000, $this->books->balance('shares')); // workers' shares only: the boat's stays the owner's
        $this->assertSame(-360000, $this->books->balance('shares_owed'));
        $this->assertSame([], app(BooksCheck::class)->problems());

        // Paying a share: against shares owed, never a document
        app(PaymentService::class)->record($this->crew['Ali'], 'out', 50000, today(), $this->books->account('cash'), 'cash', null, null, [], null, 'shares_owed');
        $this->assertSame(40000, $this->trips->sharesOwed($this->crew['Ali']));
        $this->assertSame([], app(BooksCheck::class)->problems());
    }

    public function test_a_loss_carried_by_the_owner_pays_no_shares(): void
    {
        $trip = $this->trip();
        $this->sail($trip, 100000, 300000);
        $this->trips->settle($trip);
        $this->assertSame(-200000, Num::toInt((string) $trip->refresh()->profit, Num::MONEY));
        $this->assertSame(0, Num::toInt((string) $trip->carry_out, Num::MONEY));
        $this->assertSame(0, $this->books->balance('shares'));
        $this->assertSame(0, Num::toInt((string) $this->trip()->carried_in, Num::MONEY));
    }

    public function test_a_loss_carried_into_the_next_trip_as_an_expense(): void
    {
        $first = $this->trip(null, 'carry');
        $this->sail($first, 100000, 300000);
        $this->trips->settle($first);
        $this->assertSame(200000, Num::toInt((string) $first->refresh()->carry_out, Num::MONEY));
        $next = $this->trip();
        $this->assertSame(200000, Num::toInt((string) $next->carried_in, Num::MONEY));
        $this->sail($next, 800000, 0); // 8,000 − 2,000 carried = 6,000 profit
        $this->assertSame(600000, $this->trips->figures($next)['profit']);
        // Taken once: a third trip carries nothing in
        $this->assertSame(0, Num::toInt((string) $this->trip()->carried_in, Num::MONEY));
    }

    public function test_a_member_changed_before_settlement_and_a_settled_trip_refusing_changes(): void
    {
        $trip = $this->trip([$this->crew['Hassan']->id => 'captain', $this->crew['Ali']->id => 'crew']);
        $this->sail($trip, 500000, 0); // 5 units: boat 2, Hassan 2, Ali 1
        $this->assertSame(100000, $this->shares($trip)['Ali']);
        $this->trips->setMember($trip, $this->crew['Ali'], 'crew', '2');
        $this->trips->setMember($trip, $this->crew['Moosa'], 'crew', null); // from the plan: 1
        $this->assertSame(['boat' => 142858, 'Hassan' => 142857, 'Ali' => 142857, 'Moosa' => 71428], $this->shares($trip->refresh()));
        $this->trips->removeMember($trip, TripMember::query()->where('party_id', $this->crew['Moosa']->id)->firstOrFail());
        $this->trips->settle($trip);

        foreach ([
            fn () => $this->trips->setMember($trip, $this->crew['Moosa'], 'crew', '1'),
            fn () => $this->trips->output($trip, $this->tuna, '', 1000, 100, 'stock'),
            fn () => $this->trips->expense($trip, $this->books->account('expense.fuel'), 100, today(), $this->books->account('cash')),
            fn () => $this->trips->settle($trip),
        ] as $change) {
            try {
                $change();
                $this->fail('A settled trip was changed.');
            } catch (BooksException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame([], app(BooksCheck::class)->problems());
    }

    public function test_catch_sold_to_someone_is_an_invoice_and_the_pages_follow_the_farms_words(): void
    {
        $buyer = Party::query()->create(['name' => 'Fish Market', 'is_customer' => true]);
        $trip = $this->trip();
        $this->trips->output($trip, null, 'Yellowfin', 50000, 4000, 'sold', $buyer);
        $this->assertSame(200000, $this->books->partyBalance($buyer));
        $this->assertSame(200000, $this->trips->figures($trip)['income']);

        Setting::current()->forceFill(['kind' => 'farming'])->save();
        BusinessContext::clear();
        $this->actingAs($this->shop)->get(route('seller.business.trips.index'))->assertOk()->assertSee('Harvests')->assertSee('New harvest');
        $this->actingAs($this->shop)->get(route('seller.business.trips.show', $trip->id))->assertOk()->assertSee('Harvest')->assertSee('What came back (crop)')->assertSee('Workers');
        $this->actingAs($this->shop)->get(route('seller.business.trips.sheet', $trip->id))->assertOk()->assertSee('Not settled yet');
        $this->actingAs($this->shop)->post(route('seller.business.trips.settle', $trip->id))->assertSessionHasNoErrors();
        $this->actingAs($this->shop)->get(route('seller.business.trips.show', $trip->id))->assertSee('data-settled', false);
        $shared = \Illuminate\Support\Facades\URL::temporarySignedRoute('business.trip.shared', now()->addDay(), ['shop' => $this->shop->id, 'trip' => $trip->id]);
        $this->get($shared)->assertOk()->assertSee('Hassan')->assertSee('Settled');
    }
}
