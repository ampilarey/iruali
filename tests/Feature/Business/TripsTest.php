<?php

namespace Tests\Feature\Business;

use App\Business\Billing\ShopFeature;
use App\Business\Models\Asset;
use App\Business\Models\Doc;
use App\Business\Models\Expense;
use App\Business\Models\Item;
use App\Business\Models\Party;
use App\Business\Models\Setting;
use App\Business\Models\Trip;
use App\Business\Models\TripMember;
use App\Business\Services\Books;
use App\Business\Services\BooksCheck;
use App\Business\Services\BooksException;
use App\Business\Services\DocService;
use App\Business\Services\MoneyService;
use App\Business\Services\PaymentService;
use App\Business\Services\TripService;
use App\Business\Support\BusinessContext;
use App\Business\Support\Num;
use App\Models\ShopTaxProfile;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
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
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(BooksCheck::class)->problems()));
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
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(BooksCheck::class)->problems()));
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
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(BooksCheck::class)->problems()));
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
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(BooksCheck::class)->problems()));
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
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(BooksCheck::class)->problems()));
    }

    /** @param  \Closure(): mixed  $change */
    protected function refused(\Closure $change, string $why): void
    {
        try {
            $change();
            $this->fail($why);
        } catch (BooksException) {
            $this->addToAssertionCount(1);
        }
    }

    protected function feature(string $feature, string $state): void
    {
        ShopFeature::query()->where('shop_id', $this->shop->id)->where('feature', $feature)->update(['state' => $state]);
    }

    protected function registerForGst(): void
    {
        ShopTaxProfile::create(['user_id' => $this->shop->id, 'gst_registered' => true, 'tin' => '1012345GST501', 'registered_name' => 'Catch N Go Pvt Ltd', 'business_address' => 'Malé']);
    }

    public function test_a_settled_trip_is_fixed_and_its_pages_read_the_stored_settlement(): void
    {
        $trip = $this->trip();
        $this->sail($trip, 1200000, 600000); // 6,000 profit over 6 units: Ali 1,000.00
        $fuel = Expense::query()->where('trip_id', $trip->id)->firstOrFail();
        $this->trips->settle($trip);
        $ali = TripMember::query()->where('trip_id', $trip->id)->where('party_id', $this->crew['Ali']->id)->firstOrFail();
        $this->assertSame(100000, $this->trips->sharesOwed($this->crew['Ali']));

        // Its expense cannot be undone any more, from Money or from the trip
        $this->refused(fn () => app(MoneyService::class)->voidExpense($fuel), 'A settled trip\'s expense was undone.');
        BusinessContext::clear();
        $this->actingAs($this->shop)->post(route('seller.business.expenses.void', $fuel->id))->assertSessionHasErrors();
        BusinessContext::set($this->shop);
        $this->assertNull($fuel->refresh()->voided_at);
        $this->assertSame(600000, $this->books->balance('expense.fuel'));

        // The settled page and the crew's sheet show what was booked, never a sum made again now
        TripMember::query()->whereKey($ali->id)->update(['units' => 3]); // a live sum would now give Ali 2,250.00
        BusinessContext::clear();
        $this->actingAs($this->shop)->get(route('seller.business.trips.show', $trip->id))->assertOk()
            ->assertSee('data-share="100000"', false)->assertSee('data-profit="600000"', false)->assertDontSee('2,250.00');
        $this->actingAs($this->shop)->get(route('seller.business.trips.sheet', $trip->id))->assertOk()->assertSee('1,000.00')->assertDontSee('2,250.00');
        BusinessContext::set($this->shop);
        $this->assertSame(100000, $this->trips->figures($trip->refresh())['shares'][$ali->id]);
        $this->assertSame([], app(BooksCheck::class)->problems());
    }

    public function test_a_sold_catch_is_removed_on_the_trip_page_and_never_voided_from_selling(): void
    {
        $buyer = Party::query()->create(['name' => 'Fish Market', 'is_customer' => true]);
        $trip = $this->trip();
        $out = $this->trips->output($trip, null, 'Yellowfin', 50000, 4000, 'sold', $buyer);
        $doc = Doc::query()->findOrFail($out->doc_id);
        $this->refused(fn () => app(DocService::class)->void($doc, 'Wrong buyer'), 'A trip\'s invoice was voided from Selling.');
        BusinessContext::clear();
        $this->actingAs($this->shop)->post(route('seller.business.invoices.void', $doc->id), ['reason' => 'Wrong buyer'])->assertSessionHasErrors();

        // Removed on the trip page: its invoice is voided with it, and the trip's income goes
        $this->actingAs($this->shop)->post(route('seller.business.trips.outputs.void', [$trip->id, $out->id]))->assertSessionHasNoErrors();
        BusinessContext::set($this->shop);
        $this->assertSame('void', $doc->refresh()->status);
        $this->assertNotNull($out->refresh()->voided_at);
        $this->assertSame(0, $this->books->partyBalance($buyer));
        $this->assertSame(0, $this->trips->figures($trip)['income']);
        $this->refused(fn () => $this->trips->voidOutput($trip, $out), 'A line was removed twice.');

        // An output whose invoice is void never counts, however it was voided
        $again = $this->trips->output($trip, null, 'Skipjack', 10000, 5000, 'sold', $buyer);
        app(DocService::class)->void(Doc::query()->findOrFail($again->doc_id), 'Test', bySource: true);
        $this->assertSame(0, $this->trips->figures($trip->refresh())['income']);
        $this->trips->settle($trip);
        $this->assertSame(0, $this->books->balance('shares'));
        $this->assertSame([], app(BooksCheck::class)->problems());
    }

    public function test_a_wrong_catch_line_and_a_trip_expense_are_undone_on_the_trip_page_of_a_trips_only_shop(): void
    {
        $this->feature('money', ShopFeature::OFF);
        $this->feature('selling', ShopFeature::OFF);
        $trip = $this->trip();
        $out = $this->trips->output($trip, $this->tuna, '', 1000000, 10000, 'stock'); // 1,000 kg typed for 100
        $fuel = $this->trips->expense($trip, $this->books->account('expense.fuel'), 30000, today(), $this->books->account('cash'));
        BusinessContext::clear();
        $this->actingAs($this->shop)->get(route('seller.business.trips.show', $trip->id))->assertOk()
            ->assertSee(route('seller.business.trips.outputs.void', [$trip->id, $out->id]), false)
            ->assertSee(route('seller.business.trips.expenses.void', [$trip->id, $fuel->id]), false);
        $this->actingAs($this->shop)->post(route('seller.business.trips.outputs.void', [$trip->id, $out->id]))->assertSessionHasNoErrors();
        $this->actingAs($this->shop)->post(route('seller.business.trips.expenses.void', [$trip->id, $fuel->id]))->assertSessionHasNoErrors();
        BusinessContext::set($this->shop);
        $this->tuna->refresh();
        $this->assertSame(0, Num::toInt((string) $this->tuna->stock_qty, Num::QUANTITY));
        $this->assertSame(0, Num::toInt((string) $this->tuna->stock_value, Num::MONEY));
        $this->assertSame(0, $this->books->balance('trip_income'));
        $this->assertSame(0, $this->books->balance('expense.fuel'));
        $this->assertNotNull($fuel->refresh()->voided_at);
        $figures = $this->trips->figures($trip->refresh());
        $this->assertSame([0, 0], [$figures['income'], $figures['expenses']]);
        $this->assertSame([], app(BooksCheck::class)->problems());

        // The right line, then settled: nothing can be removed or undone after that
        $right = $this->trips->output($trip, $this->tuna, '', 100000, 10000, 'stock');
        $ice = $this->trips->expense($trip, $this->books->account('expense.fuel'), 5000, today(), $this->books->account('cash'));
        $this->trips->settle($trip);
        $this->refused(fn () => $this->trips->voidOutput($trip, $right), 'A settled trip\'s line was removed.');
        $this->refused(fn () => $this->trips->undoExpense($trip, $ice), 'A settled trip\'s expense was undone.');
        $this->assertSame([], app(BooksCheck::class)->problems());
    }

    public function test_undoing_a_settlement_reopens_the_trip_unless_shares_were_paid(): void
    {
        $trip = $this->trip();
        $this->sail($trip, 1200000, 600000);
        $this->trips->settle($trip);
        $paid = app(PaymentService::class)->record($this->crew['Ali'], 'out', 40000, today(), $this->books->account('cash'), 'cash', null, null, [], null, 'shares_owed');

        BusinessContext::clear();
        $this->asShopStaff($this->shop, 'manager')->post(route('seller.business.trips.unsettle', $trip->id))->assertForbidden();
        $this->actingAs($this->shop)->post(route('seller.business.trips.unsettle', $trip->id))->assertSessionHasErrors();
        BusinessContext::set($this->shop);
        $this->assertSame('settled', $trip->refresh()->status);

        app(PaymentService::class)->void($paid);
        BusinessContext::clear();
        $this->actingAs($this->shop)->get(route('seller.business.trips.show', $trip->id))->assertSee(route('seller.business.trips.unsettle', $trip->id), false);
        $this->actingAs($this->shop)->post(route('seller.business.trips.unsettle', $trip->id))->assertSessionHasNoErrors();
        BusinessContext::set($this->shop);
        $trip->refresh();
        $this->assertTrue($trip->isOpen());
        $this->assertNull($trip->settled_at);
        $this->assertNull($trip->entry_id);
        $this->assertSame(0, $this->trips->sharesOwed($this->crew['Ali']));
        $this->assertSame(0, $this->books->balance('shares'));
        $this->assertNull(TripMember::query()->where('trip_id', $trip->id)->whereNotNull('amount')->first());

        // Corrected and settled again
        $this->trips->setMember($trip, $this->crew['Ali'], 'crew', '2');
        $this->trips->settle($trip);
        $this->assertSame(171428, $this->trips->sharesOwed($this->crew['Ali'])); // 6,000 over 7 units, 2 of them Ali's
        $this->assertSame([], app(BooksCheck::class)->problems());

        // A loss already carried into the next trip keeps its settlement
        $loss = $this->trip(null, 'carry');
        $this->sail($loss, 100000, 300000);
        $this->trips->settle($loss);
        $this->trip();
        $this->refused(fn () => $this->trips->unsettle($loss), 'A loss another trip took was settled again.');
        $this->assertSame([], app(BooksCheck::class)->problems());
    }

    public function test_an_open_trip_with_nothing_posted_can_be_voided(): void
    {
        $first = $this->trip(null, 'carry');
        $this->sail($first, 100000, 300000);
        $this->trips->settle($first); // 2,000 carried out
        $mistake = $this->trip();
        $this->assertSame(200000, Num::toInt((string) $mistake->carried_in, Num::MONEY));
        $out = $this->trips->output($mistake, $this->tuna, '', 1000, 100, 'stock');
        $this->refused(fn () => $this->trips->void($mistake), 'A trip with a catch line was voided.');
        $this->trips->voidOutput($mistake, $out);

        BusinessContext::clear();
        $this->actingAs($this->shop)->post(route('seller.business.trips.void', $mistake->id))->assertSessionHasNoErrors();
        BusinessContext::set($this->shop);
        $this->assertSame('void', $mistake->refresh()->status);
        $this->refused(fn () => $this->trips->setMember($mistake, $this->crew['Moosa'], 'crew', '1'), 'A void trip was changed.');
        $this->refused(fn () => $this->trips->settle($mistake), 'A void trip was settled.');
        // The loss it had taken goes to the next trip instead
        $this->assertSame(200000, Num::toInt((string) $this->trip()->carried_in, Num::MONEY));
        $this->assertSame([], app(BooksCheck::class)->problems());
    }

    public function test_the_shop_chooses_its_loss_rule_and_a_trip_can_change_its_terms_while_open(): void
    {
        BusinessContext::clear();
        $this->asShopStaff($this->shop, 'manager')->post(route('seller.business.setup.store'), ['kind' => 'fishing', 'loss_rule' => 'carry'])->assertForbidden();
        $this->actingAs($this->shop)->get(route('seller.business.setup'))->assertOk()->assertSee('name="loss_rule"', false);
        $this->actingAs($this->shop)->post(route('seller.business.setup.store'), ['kind' => 'fishing', 'loss_rule' => 'carry'])->assertSessionHasNoErrors();
        BusinessContext::set($this->shop);
        $this->assertSame('carry', Setting::current()->loss_rule);
        $trip = $this->trips->start($this->boat, 'From Telegram', today()); // Telegram's New trip gives no rule
        $this->assertSame('carry', $trip->loss_rule);

        BusinessContext::clear();
        $this->actingAs($this->shop)->post(route('seller.business.trips.terms', $trip->id), ['loss_rule' => 'owner', 'owner_cut_pct' => '10'])->assertSessionHasNoErrors();
        BusinessContext::set($this->shop);
        $trip->refresh();
        $this->assertSame('owner', $trip->loss_rule);
        $this->assertSame('10.00', (string) $trip->owner_cut_pct);
        $this->trips->setTerms($trip, 'owner', null);
        $this->assertNull($trip->refresh()->owner_cut_pct);
        $this->trips->settle($trip);
        $this->refused(fn () => $this->trips->setTerms($trip, 'carry', null), 'A settled trip\'s loss rule was changed.');
    }

    public function test_changes_lock_the_trip_starting_locks_the_asset_and_settling_checks_the_figures_shown(): void
    {
        $trip = $this->trip();
        $locks = [];
        DB::listen(function (QueryExecuted $query) use (&$locks) {
            if (str_contains(strtolower($query->sql), 'for update')) {
                $locks[] = $query->sql;
            }
        });
        $lockedTrip = function () use (&$locks): bool {
            $found = collect($locks)->contains(fn (string $sql) => str_contains($sql, '`biz_trips`'));
            $locks = [];

            return $found;
        };
        $this->trips->output($trip, $this->tuna, '', 1000, 10000, 'stock');
        $this->assertTrue($lockedTrip(), 'A catch line did not lock the trip.');
        $this->trips->expense($trip, $this->books->account('expense.fuel'), 100, today(), $this->books->account('cash'));
        $this->assertTrue($lockedTrip(), 'An expense did not lock the trip.');
        $this->trips->setMember($trip, $this->crew['Ali'], 'crew', '2');
        $this->assertTrue($lockedTrip(), 'A member change did not lock the trip.');
        $this->trip();
        $this->assertTrue(collect($locks)->contains(fn (string $sql) => str_contains($sql, '`biz_assets`')), 'A new trip did not lock its asset.');

        // Settling refuses figures that changed since they were shown
        $shown = TripService::fingerprint($this->trips->figures($trip));
        $this->trips->output($trip, $this->tuna, '', 1000, 10000, 'stock');
        $this->refused(fn () => $this->trips->settle($trip, null, $shown), 'Settled on figures that were not the ones shown.');
        $this->trips->settle($trip, null, TripService::fingerprint($this->trips->figures($trip)));
        $this->assertSame('settled', $trip->refresh()->status);
        $this->assertSame([], app(BooksCheck::class)->problems());
    }

    public function test_paying_shares_is_for_the_trips_people_and_says_when_it_is_more_than_owed(): void
    {
        $trip = $this->trip([$this->crew['Hassan']->id => 'captain', $this->crew['Ali']->id => 'crew']);
        $this->sail($trip, 600000, 0); // 5 units: Ali 1,200.00
        $this->trips->settle($trip);
        $stranger = Party::query()->create(['name' => 'Stranger', 'is_worker' => true]);
        $cash = $this->books->account('cash')->id;
        $pay = fn (Party $party, string $amount) => $this->actingAs($this->shop)->post(route('seller.business.trips.pay', $trip->id), [
            'party_id' => $party->id, 'amount' => $amount, 'account_id' => $cash, 'date' => today()->toDateString(),
        ]);
        BusinessContext::clear();
        $pay($stranger, '100')->assertSessionHasErrors();
        $pay($this->crew['Ali'], '1500')->assertSessionHasNoErrors()->assertSessionHas('success', fn (string $message) => str_contains($message, 'More than was owed'));
        BusinessContext::set($this->shop);
        $this->assertSame(-30000, $this->trips->sharesOwed($this->crew['Ali']));
        $this->assertSame(0, $this->trips->sharesOwed($stranger));
        $this->assertSame([], app(BooksCheck::class)->problems());
    }

    public function test_a_farm_sees_its_own_words_on_every_trip_page(): void
    {
        Setting::current()->forceFill(['kind' => 'farming'])->save();
        $trip = $this->trip();
        BusinessContext::clear();
        $this->actingAs($this->shop)->get(route('seller.business.trips.index'))->assertOk()
            ->assertSee('Field')->assertSee('Units for the field')->assertSee('<option value="field" selected', false)->assertDontSeeText('Captain')->assertDontSeeText('crew');
        $this->actingAs($this->shop)->get(route('seller.business.trips.show', $trip->id))->assertOk()
            ->assertSee('Workers')->assertSee('Lead')->assertSee('Copy the link for the workers')->assertDontSeeText('Captain')->assertDontSeeText('crew');
        $this->actingAs($this->shop)->get(route('seller.business.trips.sheet', $trip->id))->assertOk()->assertSee('Harvest')->assertDontSee('Captain');

        // A boat keeps the fishing words
        BusinessContext::set($this->shop);
        Setting::current()->forceFill(['kind' => 'fishing'])->save();
        BusinessContext::clear();
        $this->actingAs($this->shop)->get(route('seller.business.trips.show', $trip->id))->assertOk()->assertSee('Captain')->assertSee('Copy the link for the crew');
    }

    public function test_a_registered_shops_sold_catch_follows_the_items_gst_setting(): void
    {
        $this->registerForGst();
        $basis = DocService::gstBasis();
        $this->assertGreaterThan(0, $basis);
        $buyer = Party::query()->create(['name' => 'Fish Market', 'is_customer' => true]);
        $fresh = Item::query()->create(['name' => 'Fresh tuna', 'unit' => 'kg', 'kind' => 'goods', 'gst_applies' => false]);
        $loin = Item::query()->create(['name' => 'Tuna loin', 'unit' => 'kg', 'kind' => 'goods', 'gst_applies' => true]);
        $trip = $this->trip();
        $exempt = $this->trips->output($trip, $fresh, '', 10000, 5000, 'sold', $buyer);
        $taxed = $this->trips->output($trip, $loin, '', 10000, 5000, 'sold', $buyer);
        $this->assertSame(0, Num::toInt((string) Doc::query()->findOrFail($exempt->doc_id)->gst, Num::MONEY));
        $this->assertSame(Num::divideRounded(50000 * $basis, 10000), Num::toInt((string) Doc::query()->findOrFail($taxed->doc_id)->gst, Num::MONEY));
        $this->assertSame(100000, $this->trips->figures($trip)['income']); // the trip's income is before GST
        $this->assertSame([], app(BooksCheck::class)->problems());
    }

    public function test_a_registered_shops_trip_sale_takes_its_number_first_in_its_own_transaction(): void
    {
        $this->registerForGst();
        $buyer = Party::query()->create(['name' => 'Fish Market', 'is_customer' => true]);
        $trip = $this->trip();
        $base = DB::transactionLevel();
        $log = [];
        Event::listen(TransactionBeginning::class, function (TransactionBeginning $event) use (&$log) {
            $log[] = [$event->connection->transactionLevel(), 'begin'];
        });
        DB::listen(function (QueryExecuted $query) use (&$log) {
            $log[] = [$query->connection->transactionLevel(), strtolower($query->sql)];
        });
        $this->trips->output($trip, null, 'Yellowfin', 50000, 4000, 'sold', $buyer);

        // GstService::lockCounter(): the series is locked first in a transaction of its own, before any plain read
        $at = collect($log)->search(fn (array $row) => str_contains($row[1], 'invoice_sequences') && str_contains($row[1], 'for update'));
        $this->assertIsInt($at);
        $this->assertSame($base + 1, $log[$at][0], 'The number was taken inside another transaction.');
        $this->assertSame('begin', $log[$at - 1][1], 'Something was read before the number was taken.');
        $this->assertSame(200000, $this->trips->figures($trip)['income']);
        $this->assertSame([], app(BooksCheck::class)->problems());
    }

    public function test_share_units_take_three_decimals(): void
    {
        $trip = $this->trip([$this->crew['Ali']->id => 'crew']);
        BusinessContext::clear();
        $this->actingAs($this->shop)->get(route('seller.business.trips.show', $trip->id))->assertSee('name="units" type="number" min="0" max="1000" step="0.001"', false);
        $this->actingAs($this->shop)->post(route('seller.business.trips.members', $trip->id), ['party_id' => $this->crew['Ali']->id, 'role' => 'crew', 'units' => '1.125'])->assertSessionHasNoErrors();
        $this->actingAs($this->shop)->post(route('seller.business.trips.members', $trip->id), ['party_id' => $this->crew['Ali']->id, 'role' => 'crew', 'units' => '1.1255'])->assertSessionHasErrors('units');
        BusinessContext::set($this->shop);
        $this->assertSame('1.125', (string) TripMember::query()->where('trip_id', $trip->id)->where('party_id', $this->crew['Ali']->id)->value('units'));
        $this->trips->setAssetUnits($trip, '0.875');
        $this->sail($trip, 200000, 0); // 2,000 over 0.875 + 1.125 units
        $this->assertSame(['boat' => 87500, 'Ali' => 112500], $this->shares($trip));
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(BooksCheck::class)->problems()));
    }

    public function test_selling_must_be_on_to_sell_a_catch_but_trip_expenses_need_no_money_feature(): void
    {
        $this->feature('selling', ShopFeature::READ_ONLY);
        $this->feature('money', ShopFeature::OFF);
        $buyer = Party::query()->create(['name' => 'Fish Market', 'is_customer' => true]);
        $trip = $this->trip();
        BusinessContext::clear();
        $this->actingAs($this->shop)->get(route('seller.business.trips.show', $trip->id))->assertOk()->assertDontSee('Sold to someone');
        $this->actingAs($this->shop)->post(route('seller.business.trips.outputs', $trip->id), [
            'destination' => 'sold', 'description' => 'Tuna', 'quantity' => '10', 'price' => '50', 'party_id' => $buyer->id,
        ])->assertSessionHasErrors();
        BusinessContext::set($this->shop);
        $fuel = $this->books->account('expense.fuel')->id;
        $cash = $this->books->account('cash')->id;
        BusinessContext::clear();
        $this->actingAs($this->shop)->post(route('seller.business.trips.expenses', $trip->id), [
            'account_id' => $fuel, 'amount' => '100', 'date' => today()->toDateString(), 'paid_from_id' => $cash,
        ])->assertSessionHasNoErrors();
        BusinessContext::set($this->shop);
        $this->assertSame(0, Doc::query()->count());
        $this->assertSame(1, Expense::query()->where('trip_id', $trip->id)->count());
        $this->assertSame([], app(BooksCheck::class)->problems());
    }

    public function test_another_shops_account_person_or_item_in_a_trip_form_is_refused_not_dropped(): void
    {
        $trip = $this->trip();
        $fuel = $this->books->account('expense.fuel')->id;
        $buyer = Party::query()->create(['name' => 'Fish Market', 'is_customer' => true])->id;
        $other = $this->staffedShop('Other Boat');
        [$theirCash, $theirParty, $theirItem] = BusinessContext::for($other, function () {
            Setting::query()->create(['kind' => 'fishing']);
            app(Books::class)->ensureAccounts();

            return [app(Books::class)->account('cash')->id, Party::query()->create(['name' => 'Their buyer', 'is_customer' => true])->id, Item::query()->create(['name' => 'Their tuna', 'unit' => 'kg', 'kind' => 'goods'])->id];
        });
        BusinessContext::clear();
        $expense = ['account_id' => $fuel, 'amount' => '100', 'date' => today()->toDateString()];
        $this->actingAs($this->shop)->post(route('seller.business.trips.expenses', $trip->id), $expense + ['paid_from_id' => $theirCash, 'party_id' => $buyer])->assertNotFound();
        $this->actingAs($this->shop)->post(route('seller.business.trips.expenses', $trip->id), $expense + ['party_id' => $theirParty])->assertNotFound();
        $this->actingAs($this->shop)->post(route('seller.business.trips.outputs', $trip->id), ['destination' => 'stock', 'item_id' => $theirItem, 'quantity' => '1', 'price' => '10'])->assertNotFound();
        $this->actingAs($this->shop)->post(route('seller.business.trips.outputs', $trip->id), ['destination' => 'sold', 'description' => 'Tuna', 'quantity' => '1', 'price' => '10', 'party_id' => $theirParty])->assertNotFound();
        BusinessContext::set($this->shop);
        $this->assertSame(0, Expense::query()->count());
        $this->assertSame(0, Doc::query()->count());
        $this->assertSame(0, \App\Business\Models\TripOutput::query()->count());
    }
}
