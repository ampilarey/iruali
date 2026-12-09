<?php

namespace Tests\Feature\Business;

use App\Business\Billing\ShopFeature;
use App\Business\Models\Account;
use App\Business\Models\Asset;
use App\Business\Models\Doc;
use App\Business\Models\Expense;
use App\Business\Models\Item;
use App\Business\Models\Party;
use App\Business\Models\Setting;
use App\Business\Services\Books;
use App\Business\Services\BooksCheck;
use App\Business\Services\BooksException;
use App\Business\Services\MoneyService;
use App\Business\Services\TripService;
use App\Business\Support\BusinessContext;
use App\Models\AiListing;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\ActsAsShopStaff;
use Tests\TestCase;

/**
 * The final review's role fixes: an owed trip expense is a purchase, so it needs Buying (as an owed
 * expense on the Money page does); Money's Undo of a trip's expense follows the trip's own rules (the
 * Trips feature writable, a role that may change trips); and the accountant's read-only pages show no
 * form or link that its role is refused.
 */
class FinalRolesTest extends TestCase
{
    use ActsAsShopStaff, RefreshDatabase;

    protected User $shop;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-15 10:00:00');
        Notification::fake();
        Storage::fake(AiListing::DISK);
        config(['sms.driver' => 'log']);
        $this->shop = $this->staffedShop('Catch N Go');
        $this->in(function () {
            Setting::query()->create(['kind' => 'fishing']);
            app(Books::class)->ensureAccounts();
        });
    }

    protected function tearDown(): void
    {
        BusinessContext::clear();
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $work
     * @return T
     */
    protected function in(\Closure $work): mixed
    {
        return BusinessContext::for($this->shop, $work);
    }

    protected function account(string $key): Account
    {
        return $this->in(fn () => app(Books::class)->account($key));
    }

    /** @param  array<string, string>  $states  feature => on, read_only or off */
    protected function features(array $states): void
    {
        foreach ($states as $feature => $state) {
            ShopFeature::updateOrCreate(['shop_id' => $this->shop->id, 'feature' => $feature], ['state' => $state, 'billing_from' => now()->toDateString()]);
        }
    }

    protected function assertBooksRight(): void
    {
        $this->in(fn () => $this->assertSame([], app(BooksCheck::class)->problems()));
    }

    /** An open trip with one crew member, and something brought back. */
    protected function openTrip(): \App\Business\Models\Trip
    {
        return $this->in(function () {
            $boat = Asset::query()->create(['name' => 'Dhoni Hiyala', 'kind' => 'boat', 'share_plan' => ['asset' => 1, 'captain' => 1, 'crew' => 1]]);
            $crew = Party::query()->create(['name' => 'Hassan', 'is_worker' => true]);
            $tuna = Item::query()->create(['name' => 'Skipjack', 'unit' => 'kg', 'kind' => 'goods']);
            $trip = app(TripService::class)->start($boat, 'Trip 1', today(), [$crew->id => 'crew']);
            app(TripService::class)->output($trip, $tuna, '', 1000, 50000, 'stock');

            return $trip;
        });
    }

    // final-6: an owed trip expense becomes a purchase, paid only under Buying: refused while Buying is not on
    public function test_an_owed_trip_expense_is_refused_while_buying_is_not_on(): void
    {
        $this->features(['trips' => 'on', 'stock' => 'on']);
        $trip = $this->openTrip();
        $supplier = $this->in(fn () => Party::query()->create(['name' => 'Ali Fuel', 'is_supplier' => true]));
        $owed = ['account_id' => $this->account('expense.fuel')->id, 'amount' => '100', 'date' => today()->toDateString(), 'party_id' => $supplier->id];

        foreach ([null, ShopFeature::READ_ONLY] as $buying) {
            if ($buying !== null) {
                $this->features(['buying' => $buying]);
            }
            // The trip page (a request made by hand: its form always sends the account)
            $this->actingAs($this->shop)->from(route('seller.business.trips.show', $trip))->post(route('seller.business.trips.expenses', $trip), $owed)
                ->assertRedirect(route('seller.business.trips.show', $trip))
                ->assertSessionHasErrors(['trip' => 'Pick the cash or bank account it was paid from.']);
            // The service the Telegram trip expense saves through
            try {
                $this->in(fn () => app(TripService::class)->expense($trip, $this->account('expense.fuel'), 10000, today(), null, $supplier));
                $this->fail('An owed trip expense was taken while Buying is not on.');
            } catch (BooksException $e) {
                $this->assertSame('Pick the cash or bank account it was paid from.', $e->getMessage());
            }
            $this->assertSame(0, $this->in(fn () => Doc::query()->where('kind', 'purchase')->count()));
            $this->assertSame(0, $this->in(fn () => Expense::query()->count()));
        }

        // Paid from an account it is taken as before; owed, once Buying is on, it is a purchase from them
        $this->actingAs($this->shop)->post(route('seller.business.trips.expenses', $trip), $owed + ['paid_from_id' => $this->account('cash')->id])->assertSessionHasNoErrors();
        $this->features(['buying' => 'on']);
        $this->actingAs($this->shop)->post(route('seller.business.trips.expenses', $trip), $owed)->assertSessionHasNoErrors();
        $this->assertSame(1, $this->in(fn () => Doc::query()->where('kind', 'purchase')->where('status', 'posted')->count()));
        $this->assertSame(2, $this->in(fn () => Expense::query()->where('trip_id', $trip->id)->count()));
        $this->assertBooksRight();
    }

    // final-7: Money's Undo of an open trip's expense: not for a role refused trip changes, nor while Trips is not on
    public function test_money_undo_of_a_trip_expense_follows_the_trips_rules(): void
    {
        $this->features(['trips' => 'on', 'stock' => 'on', 'money' => 'on']);
        $trip = $this->openTrip();
        $expense = fn () => $this->in(fn () => app(TripService::class)->expense($trip, $this->account('expense.fuel'), 50000, today(), $this->account('cash')));
        $plain = $this->in(fn () => app(MoneyService::class)->expense($this->account('expense.fuel'), 2000, today(), $this->account('cash')));
        $first = $expense();
        $page = route('seller.business.expenses.index');
        $undo = fn (Expense $row) => route('seller.business.expenses.void', $row->id);
        $accountant = $this->staffMember($this->shop, 'accountant');
        $manager = $this->staffMember($this->shop, 'manager');

        // The accountant opens trips read-only: no Undo on a trip's expense here either, and a hand-made one is refused
        $this->actingAs($accountant)->get($page)->assertOk()->assertDontSee($undo($first))->assertSee($undo($plain));
        $this->actingAs($accountant)->from($page)->post($undo($first))->assertRedirect($page)->assertSessionHasErrors(['expense' => 'Your role cannot change trips, so this trip expense cannot be undone.']);
        $this->assertNull($this->in(fn () => Expense::query()->findOrFail($first->id)->voided_at));
        // ...and its own expenses are still its to undo
        $this->actingAs($accountant)->from($page)->post($undo($plain))->assertSessionHasNoErrors();
        $this->assertNotNull($this->in(fn () => Expense::query()->findOrFail($plain->id)->voided_at));

        // Trips read-only (an unpaid fee) or off: nobody undoes a trip's expense from Money
        foreach ([ShopFeature::READ_ONLY, ShopFeature::OFF] as $state) {
            $this->features(['trips' => $state]);
            foreach ([$this->shop, $manager] as $user) {
                $this->actingAs($user)->get($page)->assertOk()->assertDontSee($undo($first));
                $this->actingAs($user)->from($page)->post($undo($first))->assertRedirect($page)->assertSessionHasErrors(['expense' => 'Trips are not on for your shop now, so this trip expense cannot be undone.']);
            }
            $this->assertNull($this->in(fn () => Expense::query()->findOrFail($first->id)->voided_at));
        }

        // Trips on: the owner and a manager undo it from Money as before, and the trip page's own Undo works
        $this->features(['trips' => 'on']);
        $second = $expense();
        $this->actingAs($manager)->get($page)->assertOk()->assertSee($undo($first))->assertSee($undo($second));
        $this->actingAs($manager)->from($page)->post($undo($first))->assertSessionHasNoErrors();
        $this->actingAs($this->shop)->from(route('seller.business.trips.show', $trip))->post(route('seller.business.trips.expenses.void', [$trip, $second]))->assertSessionHasNoErrors();
        $this->assertNotNull($this->in(fn () => Expense::query()->findOrFail($first->id)->voided_at));
        $this->assertNotNull($this->in(fn () => Expense::query()->findOrFail($second->id)->voided_at));
        $this->assertSame(0, $this->in(fn () => app(TripService::class)->figures($trip->refresh())['expenses']));
        $this->assertBooksRight();
    }
}
