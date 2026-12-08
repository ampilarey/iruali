<?php

namespace Tests\Feature\Business;

use App\Business\Billing\BusinessAccess;
use App\Business\Billing\BusinessBilling;
use App\Business\Billing\ShopFeature;
use App\Business\Billing\ShopFeatureCharge;
use App\Business\Notifications\BusinessChargeMade;
use App\Business\Notifications\BusinessFeaturePaused;
use App\Business\Notifications\BusinessFeatureWillPause;
use App\Business\Support\BusinessContext;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\SellerAdjustment;
use App\Models\SellerPayout;
use App\Models\Setting;
use App\Models\User;
use App\Support\AdminInbox;
use App\Support\OwnShop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Concerns\ActsAsShopStaff;
use Tests\TestCase;

/**
 * Business tools part 1 (docs/BUSINESS_TOOLS_BUILD.md): features an admin switches on per shop, with a
 * price, one-time or monthly, a trial at no charge until a date; charges taken from the payout or
 * paid by transfer; read-only after the grace days unpaid, back on when paid.
 */
class BusinessFeaturesTest extends TestCase
{
    use ActsAsShopStaff, RefreshDatabase;

    protected User $shop;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Carbon::setTestNow('2027-01-10 09:00:00');
        $this->shop = $this->staffedShop('Catch N Go');
        $this->admin = User::factory()->create(['two_factor_enabled' => true]);
        $this->admin->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin'])->id);

        // A page behind business:stock, standing in for the feature pages later parts add
        Route::middleware(['web', 'auth', 'role:seller', 'business:stock'])->group(function () {
            Route::get('/seller/business/test-stock', fn () => 'stock page')->name('seller.business.test-stock');
            Route::post('/seller/business/test-stock', fn () => 'saved')->name('seller.business.test-stock.save');
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function asAdmin(): static
    {
        return $this->actingAs($this->admin)->withSession(['2fa_passed' => true]);
    }

    /** @param  array<string, array<string, mixed>>  $features */
    protected function setFeatures(array $features): void
    {
        $this->asAdmin()->put(route('admin.business.save', $this->shop), ['features' => $features])->assertSessionHasNoErrors();
    }

    protected function bill(string $day): array
    {
        Carbon::setTestNow($day.' 06:20:00');

        return app(BusinessBilling::class)->run();
    }

    /** An admin inbox row's count now (the inbox keeps its rows for the request: forgotten first) */
    protected function inbox(string $key): ?int
    {
        (fn () => static::$memo = null)->bindTo(null, AdminInbox::class)();

        return collect(AdminInbox::all())->firstWhere('key', $key)['count'] ?? null;
    }

    protected function stock(): ShopFeature
    {
        return ShopFeature::where('shop_id', $this->shop->id)->where('feature', 'stock')->sole();
    }

    public function test_a_shop_with_nothing_switched_on_sees_only_the_business_tools_page(): void
    {
        $page = $this->actingAs($this->shop)->get(route('seller.business.home'))->assertOk()
            ->assertSee('data-business-features', false)
            ->assertSee('Ask iruali to switch this on');
        $this->assertSame(9, substr_count($page->getContent(), 'data-business-feature="'));
        $this->assertSame(9, substr_count($page->getContent(), 'data-state="off"'));
        $this->get(route('seller.dashboard'))->assertSee(route('seller.business.home'), false);

        // A feature's pages are not there at all
        $this->get('/seller/business/test-stock')->assertNotFound();
        $this->post('/seller/business/test-stock')->assertNotFound();
        $this->assertSame(ShopFeature::OFF, BusinessAccess::state($this->shop, 'people'));
        $this->assertSame(0, ShopFeature::count());

        // A manager sees the page but not the fees or the asking (the owner's); a packer does not see it
        $this->asShopStaff($this->shop, 'manager')->get(route('seller.business.home'))->assertOk()->assertDontSee('Ask iruali to switch this on');
        $this->asShopStaff($this->shop, 'packer')->get(route('seller.business.home'))->assertForbidden();
    }

    public function test_asking_for_a_feature_reaches_the_admin_inbox_once_a_week(): void
    {
        $this->actingAs($this->shop)->post(route('seller.business.ask', 'trips'))->assertSessionHas('success', 'Thank you. iruali will look at your request and let you know.');
        $this->actingAs($this->shop)->post(route('seller.business.ask', 'trips'))->assertSessionHas('success', 'You have already asked. iruali will let you know when it is switched on for your shop.');
        $this->actingAs($this->shop)->post(route('seller.business.ask', 'nonsense'))->assertNotFound();
        $this->actingAs($this->shop)->post(route('seller.business.ask', 'people'))->assertNotFound();

        $row = ShopFeature::where('shop_id', $this->shop->id)->sole();
        $this->assertSame(['trips', ShopFeature::OFF], [$row->feature, $row->state]);
        $this->assertSame(1, $this->inbox('business_requests'));
        $this->asAdmin()->get(route('admin.business.index'))->assertOk()->assertSee('Catch N Go')->assertSee('(asked 10 Jan)');

        // A week later it can be asked again; switched on, the ask is answered
        Carbon::setTestNow('2027-01-18 09:00:00');
        $this->actingAs($this->shop)->post(route('seller.business.ask', 'trips'))->assertSessionHas('success', 'Thank you. iruali will look at your request and let you know.');
        $this->setFeatures(['trips' => ['state' => 'on', 'price' => 0]]);
        $this->assertNull($row->fresh()->asked_at);
    }

    public function test_a_trial_charges_nothing_until_the_day_after_it_ends_then_monthly_in_advance(): void
    {
        $this->setFeatures(['stock' => ['state' => 'on', 'price' => '150', 'billing' => 'monthly', 'trial_until' => '2027-01-31', 'note' => 'Pilot']]);
        $this->assertTrue(BusinessAccess::on($this->shop, 'stock'));
        $this->assertSame(ShopFeature::ON, BusinessAccess::state($this->shop, 'people'), 'people comes with any other feature');
        $this->assertSame('2027-01-10', $this->stock()->billing_from->toDateString());
        $this->assertSame(1, AuditLog::where('action', 'business.feature.changed')->count());

        // During the trial: the page opens, a save works, nothing is charged
        $this->actingAs($this->shop)->get('/seller/business/test-stock')->assertOk()->assertSee('stock page');
        $this->actingAs($this->shop)->post('/seller/business/test-stock')->assertOk();
        $this->bill('2027-01-31');
        $this->assertSame(0, ShopFeatureCharge::count());
        $this->actingAs($this->shop)->get(route('seller.business.home'))->assertSee('free until 31 Jan 2027');

        // The day after the trial: the first month, taken from the next payout
        $this->assertSame(1, $this->bill('2027-02-01')['charged']);
        $charge = ShopFeatureCharge::sole();
        $this->assertSame(['2027-02-01', '2027-02-28', '150.00', 'due'], [$charge->period_from->toDateString(), $charge->period_to->toDateString(), $charge->amount, $charge->status]);
        $adjustment = SellerAdjustment::sole();
        $this->assertSame(['-150.00', $charge->id], [$adjustment->amount, $adjustment->shop_feature_charge_id]);
        $this->assertStringContainsString('Business tools: Stock (1 Feb – 28 Feb 2027)', $adjustment->reason);
        Notification::assertSentTo($this->shop, BusinessChargeMade::class);

        // Running again the same day, or a week later, charges nothing more; the next month on its day
        $this->assertSame(0, $this->bill('2027-02-01')['charged']);
        $this->asAdmin()->post(route('admin.business.charges.transfer', $charge))->assertSessionHasNoErrors();
        $this->assertSame(0, $this->bill('2027-02-20')['charged']);
        $this->assertSame(1, $this->bill('2027-03-01')['charged']);
        $this->assertSame(['2027-02-01', '2027-03-01'], ShopFeatureCharge::orderBy('id')->pluck('period_from')->map->toDateString()->all());

        // Free features and price-zero features never charge
        $this->setFeatures(['buying' => ['state' => 'on', 'price' => '0']]);
        $this->assertSame(0, $this->bill('2027-03-02')['charged']);
    }

    public function test_a_charge_unpaid_after_the_grace_days_turns_the_feature_read_only_and_paying_turns_it_on(): void
    {
        $this->setFeatures(['stock' => ['state' => 'on', 'price' => '200', 'billing' => 'monthly']]);
        $this->bill('2027-01-10');
        $charge = ShopFeatureCharge::sole();
        $this->assertSame('2027-01-24', $charge->lastDay()->toDateString());

        // Three days before it turns read-only (on the 25th): a warning, once
        $this->assertSame(0, $this->bill('2027-01-21')['warned']);
        $this->assertSame(1, $this->bill('2027-01-22')['warned']);
        $this->assertSame(0, $this->bill('2027-01-23')['warned']);
        Notification::assertSentToTimes($this->shop, BusinessFeatureWillPause::class, 1);

        // The last day is still on; the day after, read-only
        $this->assertSame(0, $this->bill('2027-01-24')['paused']);
        $this->assertSame(1, $this->bill('2027-01-25')['paused']);
        $this->assertSame([ShopFeature::READ_ONLY, true], [$this->stock()->state, $this->stock()->held_at !== null]);
        Notification::assertSentTo($this->shop, BusinessFeaturePaused::class);
        $this->assertSame(1, $this->inbox('business_unpaid'));

        // Read-only: pages open, nothing can be changed
        $this->actingAs($this->shop)->get('/seller/business/test-stock')->assertOk();
        $this->actingAs($this->shop)->from('/seller/business/test-stock')->post('/seller/business/test-stock')
            ->assertRedirect('/seller/business/test-stock')->assertSessionHas('error', 'This feature is read-only until its fee is paid. You can still see and download everything.');
        $this->actingAs($this->shop)->postJson('/seller/business/test-stock')->assertForbidden();
        $this->actingAs($this->shop)->get(route('seller.business.home'))->assertSee('data-feature-held', false);

        // While it is read-only for the unpaid fee, no new month is charged
        $this->assertSame(0, $this->bill('2027-02-10')['charged']);
        $this->assertSame(0, $this->bill('2027-03-10')['charged']);

        // The admin records a transfer: it is on again at once, and charged again from that day
        Carbon::setTestNow('2027-03-15 11:00:00');
        $this->asAdmin()->post(route('admin.business.charges.transfer', $charge), ['reference' => 'BML 12345'])->assertSessionHasNoErrors();
        $charge->refresh();
        $this->assertSame(['paid', 'transfer', 'BML 12345', '2027-03-15'], [$charge->status, $charge->paid_by, $charge->reference, $charge->paid_on->toDateString()]);
        $this->assertNull($charge->seller_adjustment_id);
        $this->assertSame(0, SellerAdjustment::count(), 'the paid month is no longer taken from the payout');
        $this->assertSame([ShopFeature::ON, null], [$this->stock()->state, $this->stock()->held_at]);
        $this->assertMatchesRegularExpression('/^INV-B-\d{6}$/', (string) $charge->receipt_number);
        $this->actingAs($this->shop)->post('/seller/business/test-stock')->assertOk();
        $this->assertSame(1, $this->bill('2027-03-16')['charged']);
        $next = ShopFeatureCharge::latest('id')->first();
        $this->assertSame(['2027-03-15', '2027-04-14', '2027-03-16'], [$next->period_from->toDateString(), $next->period_to->toDateString(), $next->due_on->toDateString()], 'the read-only weeks are not charged; never due before the day it is made');

        // Paid twice is refused
        $this->asAdmin()->post(route('admin.business.charges.transfer', $charge))->assertSessionHasErrors('charge');
    }

    public function test_a_charge_taken_from_a_paid_payout_counts_as_paid_with_a_receipt(): void
    {
        Setting::set(['gst_registered' => 1, 'gst_tin' => '1000001GST501', 'gst_rate' => 8]);
        $this->setFeatures(['trips' => ['state' => 'on', 'price' => '540', 'billing' => 'one_time']]);
        $this->bill('2027-01-10');
        $charge = ShopFeatureCharge::sole();
        $this->assertSame(['540.00', '40.00', null], [$charge->amount, $charge->gst_amount, $charge->period_to], 'the price includes GST: 540 × 8/108');
        $this->assertSame(0, $this->bill('2027-03-10')['charged'], 'a one-time feature is charged once');

        // In a payout batch not yet paid: the admin cannot record a transfer for it
        $payout = SellerPayout::create(['seller_id' => $this->shop->id, 'amount' => 1000, 'status' => 'pending']);
        SellerAdjustment::whereKey($charge->seller_adjustment_id)->update(['payout_id' => $payout->id]);
        $this->asAdmin()->post(route('admin.business.charges.transfer', $charge))->assertSessionHasErrors('charge');
        $this->asAdmin()->post(route('admin.business.charges.waive', $charge))->assertSessionHasErrors('charge');
        $this->assertSame(ShopFeatureCharge::DUE, $charge->fresh()->status);

        // The payout is paid: the charge is paid on that day, with iruali's tax invoice
        $payout->forceFill(['status' => 'paid', 'paid_at' => '2027-01-15 10:00:00'])->save();
        $this->assertSame(1, $this->bill('2027-01-16')['paid']);
        $charge->refresh();
        $this->assertSame(['paid', 'payout', '2027-01-15', 'Payout #'.$payout->id], [$charge->status, $charge->paid_by, $charge->paid_on->toDateString(), $charge->reference]);

        $receipt = $this->actingAs($this->shop)->get(route('seller.business.receipt', $charge->id))->assertOk()
            ->assertSee('data-business-receipt', false)->assertSee('Tax invoice')->assertSee((string) $charge->receipt_number)->assertSee('Trips and shares');
        $this->assertStringContainsString('1000001GST501', $receipt->getContent());
        $this->asAdmin()->get(route('admin.business.charges.receipt', $charge))->assertOk();

        // Another shop cannot open it
        $other = $this->staffedShop('Reef Traders');
        $this->actingAs($other)->get(route('seller.business.receipt', $charge->id))->assertNotFound();
    }

    public function test_a_real_payout_takes_the_fee_and_shows_it_to_the_shop(): void
    {
        // The shop has MVR 900 of earnings waiting, and a MVR 150 fee
        $this->shop->bankAccount()->create(['bank' => 'bml', 'account_name' => 'Catch N Go', 'account_number' => '7730000000001']);
        $order = \App\Models\Order::factory()->create(['status' => 'delivered', 'payment_status' => 'paid']);
        \App\Models\SellerOrder::create(['order_id' => $order->id, 'seller_id' => $this->shop->id, 'status' => 'delivered', 'subtotal' => 1000, 'commission_rate' => 10, 'commission_amount' => 100, 'seller_earnings' => 900]);
        $this->setFeatures(['stock' => ['state' => 'on', 'price' => '150', 'billing' => 'monthly']]);
        $this->bill('2027-01-10');
        $payouts = app(\App\Services\PayoutService::class);
        $this->assertEquals(750.0, $payouts->balances($this->shop)['available'], 'earnings less the fee');

        // The admin pays the shop (the marketplace's own payout code, untouched): MVR 750 leaves, the fee is settled
        Carbon::setTestNow('2027-01-12 10:00:00');
        $payout = $payouts->createPayout($this->shop, null, 'TRX-9', null, $this->admin);
        $this->assertNotNull($payout);
        $this->assertSame('750.00', $payout->fresh()->amount);

        // The fee counts as paid as soon as the shop opens its Business tools page (no wait for the nightly run)
        $page = $this->actingAs($this->shop)->get(route('seller.business.home'))->assertOk()->assertDontSee('data-business-due', false);
        $charge = ShopFeatureCharge::sole();
        $this->assertSame(['paid', 'payout', '2027-01-12'], [$charge->status, $charge->paid_by, $charge->paid_on->toDateString()]);
        $this->assertStringContainsString(route('seller.business.receipt', $charge->id), $page->getContent());
        $this->assertSame(0, $this->bill('2027-01-30')['paused']);

        // iruali's invoice for that payout counts the fee among the deductions settled
        $invoice = app(\App\Services\GstService::class)->commissionInvoice($payout->fresh());
        $this->assertEquals(-150.0, $invoice['adjustments']);
        // ... and the shop's earnings page names it
        $this->actingAs($this->shop)->get(route('seller.earnings'))->assertOk()->assertSee('Business tools: Stock');
    }

    public function test_waive_and_void_drop_the_payout_deduction(): void
    {
        $this->setFeatures(['stock' => ['state' => 'on', 'price' => '100', 'billing' => 'monthly'], 'buying' => ['state' => 'on', 'price' => '80', 'billing' => 'monthly']]);
        $this->bill('2027-01-10');
        [$first, $second] = ShopFeatureCharge::orderBy('id')->get()->all();
        $this->asAdmin()->post(route('admin.business.charges.waive', $first))->assertSessionHasNoErrors();
        $this->asAdmin()->post(route('admin.business.charges.void', $second))->assertSessionHasNoErrors();
        $this->assertSame(['waived', 'void'], [$first->fresh()->status, $second->fresh()->status]);
        $this->assertSame(0, SellerAdjustment::count());
        $this->assertSame(2, AuditLog::whereIn('action', ['business.charge.waived', 'business.charge.void'])->count());
        $this->assertSame(0, $this->bill('2027-01-30')['paused'], 'nothing due, nothing paused');
    }

    public function test_an_admin_read_only_or_off_is_not_charged_and_iruali_s_own_shop_never_is(): void
    {
        $this->setFeatures(['stock' => ['state' => 'read_only', 'price' => '100', 'billing' => 'monthly'], 'money' => ['state' => 'off', 'price' => '100', 'billing' => 'monthly']]);
        $this->assertSame(0, $this->bill('2027-02-10')['charged']);
        $this->assertSame(ShopFeature::READ_ONLY, BusinessAccess::state($this->shop, 'people'));

        $own = $this->staffedShop('iruali Direct');
        Setting::set(['own_shop_id' => $own->id]);
        OwnShop::flush();
        foreach (array_keys((array) config('business.features')) as $feature) {
            $this->assertTrue(BusinessAccess::on($own, $feature));
        }
        $this->asAdmin()->put(route('admin.business.save', $own), ['features' => ['stock' => ['state' => 'on', 'price' => '100', 'billing' => 'monthly']]]);
        $this->assertSame(0, $this->bill('2027-03-10')['charged']);
        $this->actingAs($own)->get(route('seller.business.home'))->assertOk()->assertSee('data-own-shop', false);
        $this->asAdmin()->get(route('admin.business.shop', $own))->assertOk()->assertSee('data-own-shop', false);
    }

    public function test_a_feature_is_never_charged_for_days_it_was_free_off_or_already_paid_for(): void
    {
        $periods = fn () => ShopFeatureCharge::orderBy('id')->get()->map(fn ($c) => $c->period_from->toDateString().' '.$c->amount)->all();
        // Each fee is paid, so none turns the feature read-only here
        $pay = fn () => ShopFeatureCharge::where('status', 'due')->get()->each(fn ($c) => $this->asAdmin()->post(route('admin.business.charges.transfer', $c))->assertSessionHasNoErrors());

        // Free from 10 January; a price from 1 June: June is the first month charged, not the months it was free
        $this->setFeatures(['stock' => ['state' => 'on', 'price' => '0']]);
        $this->bill('2027-05-31');
        Carbon::setTestNow('2027-06-01 09:00:00');
        $this->setFeatures(['stock' => ['state' => 'on', 'price' => '150', 'billing' => 'monthly']]);
        $this->bill('2027-06-01');
        $this->assertSame(['2027-06-01 150.00'], $periods());
        $pay();

        // Switched off on 20 June, on again on 5 September: nothing for the months it was off
        Carbon::setTestNow('2027-06-20 09:00:00');
        $this->setFeatures(['stock' => ['state' => 'off', 'price' => '150', 'billing' => 'monthly']]);
        $this->assertSame(0, $this->bill('2027-08-15')['charged']);
        Carbon::setTestNow('2027-09-05 09:00:00');
        $this->setFeatures(['stock' => ['state' => 'on', 'price' => '150', 'billing' => 'monthly']]);
        $this->bill('2027-09-05');
        $this->assertSame(['2027-06-01 150.00', '2027-09-05 150.00'], $periods());
        $pay();

        // Off and on again inside the month already charged (5 Sep – 4 Oct): not charged twice for it
        Carbon::setTestNow('2027-09-10 09:00:00');
        $this->setFeatures(['stock' => ['state' => 'off', 'price' => '150', 'billing' => 'monthly']]);
        Carbon::setTestNow('2027-09-20 09:00:00');
        $this->setFeatures(['stock' => ['state' => 'on', 'price' => '150', 'billing' => 'monthly']]);
        $this->assertSame(0, $this->bill('2027-09-20')['charged']);
        $this->assertSame(1, $this->bill('2027-10-05')['charged']);
        $this->assertSame('2027-10-05 150.00', last($periods()));
        $pay();

        // A new price applies from the next month charged
        Carbon::setTestNow('2027-10-20 09:00:00');
        $this->setFeatures(['stock' => ['state' => 'on', 'price' => '200', 'billing' => 'monthly']]);
        $this->assertSame(0, $this->bill('2027-10-20')['charged']);
        $this->bill('2027-11-05');
        $this->assertSame('2027-11-05 200.00', last($periods()));

        // A suspended shop has no Business tools, and is not charged for them
        $this->shop->forceFill(['status' => 'suspended'])->save();
        $this->assertSame(0, $this->bill('2027-12-05')['charged']);
    }

    public function test_a_one_time_fee_made_in_error_and_voided_is_charged_again_at_the_right_price(): void
    {
        $this->setFeatures(['trips' => ['state' => 'on', 'price' => '900', 'billing' => 'one_time']]);
        $this->bill('2027-01-10');
        $this->asAdmin()->post(route('admin.business.charges.void', ShopFeatureCharge::sole()))->assertSessionHasNoErrors();
        $this->setFeatures(['trips' => ['state' => 'on', 'price' => '500', 'billing' => 'one_time']]);
        $this->assertSame(1, $this->bill('2027-01-11')['charged']);
        $this->assertSame(['void 900.00', 'due 500.00'], ShopFeatureCharge::orderBy('id')->get()->map(fn ($c) => $c->status.' '.$c->amount)->all());
        // Waived is settled: not charged again
        $this->asAdmin()->post(route('admin.business.charges.waive', ShopFeatureCharge::where('status', 'due')->sole()))->assertSessionHasNoErrors();
        $this->assertSame(0, $this->bill('2027-02-11')['charged']);

        // A monthly feature changed to one-time owes the one-time fee once
        $this->setFeatures(['stock' => ['state' => 'on', 'price' => '100', 'billing' => 'monthly']]);
        $this->bill('2027-02-11');
        $this->asAdmin()->post(route('admin.business.charges.transfer', ShopFeatureCharge::where('feature', 'stock')->sole()))->assertSessionHasNoErrors();
        Carbon::setTestNow('2027-02-20 09:00:00');
        $this->setFeatures(['stock' => ['state' => 'on', 'price' => '1000', 'billing' => 'one_time']]);
        $this->assertSame(1, $this->bill('2027-03-11')['charged']);
        $this->assertSame(0, $this->bill('2027-04-11')['charged']);
        $this->assertSame(['100.00', '1000.00'], ShopFeatureCharge::where('feature', 'stock')->orderBy('id')->pluck('amount')->all());
    }

    public function test_business_context_follows_the_shop_and_is_cleared_after_the_response(): void
    {
        Route::middleware(['web', 'auth', 'role:seller', 'business'])->get('/seller/business/test-context', fn () => (string) BusinessContext::shopId());
        $this->actingAs($this->shop)->get('/seller/business/test-context')->assertOk()->assertSee((string) $this->shop->id);
        $this->assertNull(BusinessContext::shopId(), 'cleared once the response is sent');
    }

    public function test_the_admin_pages_work_and_only_for_admins(): void
    {
        $this->setFeatures(['stock' => ['state' => 'on', 'price' => '150', 'billing' => 'monthly']]);
        $this->bill('2027-01-10');
        $this->asAdmin()->get(route('admin.business.index'))->assertOk()->assertSee('data-business-shops', false)->assertSee('Catch N Go');
        $this->asAdmin()->get(route('admin.business.shop', $this->shop))->assertOk()->assertSee('data-business-charges', false)->assertSee('Record transfer');
        $this->asAdmin()->put(route('admin.business.save', $this->shop), ['features' => ['stock' => ['state' => 'sideways']]])->assertSessionHasErrors();

        $support = User::factory()->create(['two_factor_enabled' => true]);
        $support->roles()->attach(Role::firstOrCreate(['name' => 'support'], ['display_name' => 'Support'])->id);
        $this->actingAs($support)->withSession(['2fa_passed' => true])->get(route('admin.business.index'))->assertForbidden();
        $this->actingAs($this->shop)->get(route('admin.business.index'))->assertForbidden();
    }

    /** One feature's part of the seller's Business tools page */
    protected function featureHtml(string $page, string $key): string
    {
        $this->assertSame(1, preg_match('#<li[^>]*data-business-feature="'.$key.'".*?</li>#s', $page, $m), "no {$key} on the page");

        return $m[0];
    }

    /** @return list<string> "feature period_from due due_on amount" per charge, oldest first */
    protected function charges(): array
    {
        return ShopFeatureCharge::orderBy('id')->get()->map(fn ($c) => $c->feature.' '.$c->period_from->toDateString().' due '.$c->due_on->toDateString().' '.$c->amount)->all();
    }

    public function test_clearing_or_shortening_a_trial_never_charges_the_free_months(): void
    {
        $trial = fn (string $price, ?string $until) => ['state' => 'on', 'price' => $price, 'billing' => 'monthly', 'trial_until' => $until];
        $this->setFeatures(['stock' => $trial('100', '2027-06-30'), 'buying' => $trial('80', '2027-06-30'), 'selling' => $trial('60', '2027-06-30')]);
        $this->assertSame(0, $this->bill('2027-02-28')['charged']);

        // 1 March: stock's trial is cleared, buying's ends on 15 March, selling's is set to a day already past
        Carbon::setTestNow('2027-03-01 09:00:00');
        $this->setFeatures(['stock' => $trial('100', ''), 'buying' => $trial('80', '2027-03-15'), 'selling' => $trial('60', '2027-02-01')]);
        $counts = $this->bill('2027-03-02');
        $this->assertSame([2, 0], [$counts['charged'], $counts['paused']]);
        $this->assertSame(['stock 2027-03-01 due 2027-03-02 100.00', 'selling 2027-03-01 due 2027-03-02 60.00'], $this->charges(), 'charged from the day the trial was cleared, never for the free months');
        $this->assertSame(0, $this->bill('2027-03-15')['charged']);
        $counts = $this->bill('2027-03-16');
        $this->assertSame([1, 0], [$counts['charged'], $counts['paused']]);
        $this->assertSame('buying 2027-03-16 due 2027-03-16 80.00', last($this->charges()));
        $this->assertSame('2027-03-16', ShopFeatureCharge::where('feature', 'stock')->sole()->lastDay()->toDateString(), 'the grace days run from the day it was made');
        foreach (['stock', 'buying', 'selling'] as $feature) {
            $this->assertTrue(BusinessAccess::on($this->shop, $feature));
        }
        $this->assertSame([], app(\App\Business\Services\BooksCheck::class)->problems());
    }

    public function test_a_voided_one_time_fee_made_again_is_due_from_the_day_it_is_made(): void
    {
        $this->setFeatures(['trips' => ['state' => 'on', 'price' => '900', 'billing' => 'one_time']]);
        $this->bill('2027-01-10');

        // A wrong price noticed a month and a half later
        Carbon::setTestNow('2027-03-01 09:00:00');
        $this->asAdmin()->post(route('admin.business.charges.void', ShopFeatureCharge::sole()))->assertSessionHasNoErrors();
        $this->setFeatures(['trips' => ['state' => 'on', 'price' => '500', 'billing' => 'one_time']]);
        $counts = $this->bill('2027-03-02');
        $this->assertSame([1, 0, 0], [$counts['charged'], $counts['paused'], $counts['warned']]);
        $charge = ShopFeatureCharge::where('status', 'due')->sole();
        $this->assertSame(['500.00', '2027-03-02', '2027-03-16'], [$charge->amount, $charge->due_on->toDateString(), $charge->lastDay()->toDateString()]);
        $this->assertTrue(BusinessAccess::on($this->shop, 'trips'));
        $this->assertSame([], app(\App\Business\Services\BooksCheck::class)->problems());
    }

    public function test_a_suspended_shop_is_never_charged_paused_or_told_for_the_time_it_was_suspended(): void
    {
        $this->setFeatures(['stock' => ['state' => 'on', 'price' => '100', 'billing' => 'monthly']]);
        $this->bill('2027-01-10');
        Carbon::setTestNow('2027-01-20 09:00:00');
        $this->shop->forceFill(['status' => 'suspended'])->save();
        Notification::fake();

        // Suspended: nothing charged, no warning, not turned read-only, nothing sent
        foreach (['2027-01-22', '2027-01-25', '2027-02-10', '2027-03-10', '2027-04-01'] as $day) {
            $counts = $this->bill($day);
            $this->assertSame([0, 0, 0], [$counts['charged'], $counts['warned'], $counts['paused']], $day);
        }
        Notification::assertNothingSent();
        $this->assertSame([ShopFeature::ON, null], [$this->stock()->state, $this->stock()->held_at]);

        // Reinstated on 1 April: charged from the next day, due that day
        Carbon::setTestNow('2027-04-01 09:00:00');
        $this->shop->forceFill(['status' => 'active'])->save();
        $counts = $this->bill('2027-04-02');
        $this->assertSame([1, 0], [$counts['charged'], $counts['paused']]);
        $this->assertSame(['stock 2027-01-10 due 2027-01-10 100.00', 'stock 2027-04-02 due 2027-04-02 100.00'], $this->charges());

        // January's fee, still unpaid, gets its grace days again from the end of the suspension, with the warning
        $this->assertSame('2027-04-15', ShopFeatureCharge::orderBy('id')->first()->lastDay()->toDateString());
        $this->assertSame(1, $this->bill('2027-04-13')['warned']);
        $this->assertSame(0, $this->bill('2027-04-15')['paused']);
        $this->assertSame(1, $this->bill('2027-04-16')['paused']);
        $this->assertSame([], app(\App\Business\Services\BooksCheck::class)->problems());
    }

    public function test_the_seller_page_shows_a_price_only_for_a_feature_being_charged(): void
    {
        $monthly = fn (string $state, string $price) => ['state' => $state, 'price' => $price, 'billing' => 'monthly'];
        $this->setFeatures(['stock' => $monthly('on', '100'), 'buying' => $monthly('on', '80'), 'selling' => $monthly('on', '60')]);
        $this->bill('2027-01-10');
        foreach (ShopFeatureCharge::all() as $charge) {
            $this->asAdmin()->post(route('admin.business.charges.transfer', $charge))->assertSessionHasNoErrors();
        }

        // 15 January: stock switched off (still readable for 90 days), buying set to read-only
        Carbon::setTestNow('2027-01-15 09:00:00');
        $this->setFeatures(['stock' => $monthly('off', '100'), 'buying' => $monthly('read_only', '80'), 'selling' => $monthly('on', '60')]);
        $this->assertSame(1, $this->bill('2027-02-10')['charged'], 'only selling is charged');
        $page = $this->actingAs($this->shop)->get(route('seller.business.home'))->assertOk()->getContent();
        foreach (['stock', 'buying'] as $feature) {
            $html = $this->featureHtml($page, $feature);
            $this->assertStringContainsString('data-state="read_only"', $html);
            $this->assertStringNotContainsString('data-feature-price', $html, $feature.' is not charged');
            $this->assertStringContainsString('Ask iruali to switch this on', $html, $feature.' can be asked for again');
        }
        $this->assertStringContainsString('until 15 Apr 2027', $this->featureHtml($page, 'stock'));
        $this->assertStringContainsString('next charge 10 Mar 2027', $this->featureHtml($page, 'selling'));

        // Read-only for its unpaid fee: says so, with no price or next charge
        $this->bill('2027-02-25');
        $page = $this->actingAs($this->shop)->get(route('seller.business.home'))->assertOk()->assertSee('data-business-due', false)->getContent();
        $selling = $this->featureHtml($page, 'selling');
        $this->assertStringContainsString('data-feature-held', $selling);
        $this->assertStringNotContainsString('data-feature-price', $selling);
        $this->assertStringNotContainsString('Ask iruali to switch this on', $selling);

        // The fees are the owner's: a manager does not see what is unpaid
        $this->asShopStaff($this->shop, 'manager')->get(route('seller.business.home'))->assertOk()->assertDontSee('data-business-due', false);
    }

    public function test_an_admin_switching_a_paused_feature_back_on_is_not_undone_by_the_next_run(): void
    {
        $this->setFeatures(['stock' => ['state' => 'on', 'price' => '200', 'billing' => 'monthly']]);
        $this->bill('2027-01-10');
        $this->assertSame(1, $this->bill('2027-01-25')['paused']);

        // 26 January: the admin switches it on while the fee is unpaid: it stays on for the grace days from today
        Carbon::setTestNow('2027-01-26 09:00:00');
        $this->asAdmin()->put(route('admin.business.save', $this->shop), ['features' => ['stock' => ['state' => 'on', 'price' => '200', 'billing' => 'monthly']]])
            ->assertSessionHasNoErrors()->assertSessionHas('success', fn ($message) => str_contains($message, '9 Feb 2027'));
        $this->assertSame(0, $this->bill('2027-01-27')['paused']);
        $this->assertSame(ShopFeature::ON, $this->stock()->state);
        $this->assertSame('2027-02-09', ShopFeatureCharge::sole()->lastDay()->toDateString());
        $this->asAdmin()->get(route('admin.business.shop', $this->shop))->assertOk()->assertSee('data-grace', false)->assertSee('9 Feb 2027');

        // Still unpaid: warned three days before, read-only again after that day
        $this->assertSame(1, $this->bill('2027-02-07')['warned']);
        $this->assertSame(0, $this->bill('2027-02-09')['paused']);
        $counts = $this->bill('2027-02-10');
        $this->assertSame([1, 0], [$counts['paused'], $counts['charged']], 'read-only from today, so the month starting today is not charged');
        $this->assertSame(ShopFeature::READ_ONLY, $this->stock()->state);
    }

    public function test_a_fee_paid_through_a_payout_turns_its_feature_on_at_once(): void
    {
        $this->setFeatures(['stock' => ['state' => 'on', 'price' => '200', 'billing' => 'monthly']]);
        $this->bill('2027-01-10');
        $this->bill('2027-01-25');
        $this->assertSame(ShopFeature::READ_ONLY, $this->stock()->state);

        // 26 January: a payout takes the fee and is paid; the shop opens its Business tools page
        Carbon::setTestNow('2027-01-26 10:00:00');
        $charge = ShopFeatureCharge::sole();
        $payout = SellerPayout::create(['seller_id' => $this->shop->id, 'amount' => 500, 'status' => 'pending']);
        $payout->forceFill(['status' => 'paid', 'paid_at' => now()])->save();
        SellerAdjustment::whereKey($charge->seller_adjustment_id)->update(['payout_id' => $payout->id]);
        $page = $this->actingAs($this->shop)->get(route('seller.business.home'))->assertOk()->getContent();
        $this->assertSame('paid', $charge->fresh()->status);
        $this->assertSame([ShopFeature::ON, null], [$this->stock()->state, $this->stock()->held_at]);
        $this->assertStringNotContainsString('data-feature-held', $this->featureHtml($page, 'stock'));
        $this->actingAs($this->shop)->post('/seller/business/test-stock')->assertOk();
    }

    public function test_the_receipt_keeps_the_tax_details_it_was_issued_with_and_counts_in_iruali_s_gst_report(): void
    {
        Setting::set(['gst_registered' => 1, 'gst_tin' => '1000001GST501', 'gst_rate' => 8]);
        \App\Models\ShopTaxProfile::create(['user_id' => $this->shop->id, 'gst_registered' => true, 'tin' => '1012345GST501', 'registered_name' => 'Catch N Go Pvt Ltd', 'business_address' => 'M. Coral House, Malé']);
        $this->setFeatures(['trips' => ['state' => 'on', 'price' => '540', 'billing' => 'one_time']]);
        $this->bill('2027-01-10');
        $this->asAdmin()->post(route('admin.business.charges.transfer', ShopFeatureCharge::sole()), ['reference' => 'BML 1'])->assertSessionHasNoErrors();
        $charge = ShopFeatureCharge::sole();

        // Later the shop's registered name, TIN and address change, and so does iruali's TIN
        \App\Models\ShopTaxProfile::where('user_id', $this->shop->id)->update(['tin' => '1099999GST501', 'registered_name' => 'New Name Pvt Ltd', 'business_address' => 'Somewhere else']);
        Setting::set(['gst_tin' => '1000002GST501']);
        $receipt = $this->actingAs($this->shop)->get(route('seller.business.receipt', $charge->id))->assertOk()->getContent();
        foreach (['Catch N Go Pvt Ltd', '1012345GST501', 'M. Coral House, Malé', '1000001GST501', 'Tax invoice'] as $text) {
            $this->assertStringContainsString(e($text), $receipt);
        }
        foreach (['New Name Pvt Ltd', '1099999GST501', 'Somewhere else', '1000002GST501'] as $text) {
            $this->assertStringNotContainsString($text, $receipt);
        }

        // iruali's GST report for January counts the fee and the GST in it
        $report = app(\App\Services\GstReportService::class)->build('2027-01');
        $this->assertSame(['amount' => 540.0, 'gst' => 40.0, 'refunded' => 0.0, 'refunded_gst' => 0.0, 'net' => 540.0, 'net_gst' => 40.0], $report['iruali']['business']);
        $this->assertSame([540.0, 40.0], [$report['iruali_totals']['net'], $report['iruali_totals']['net_gst']]);
        $this->assertSame(0.0, app(\App\Services\GstReportService::class)->build('2026-12')['iruali']['business']['amount']);
        $this->asAdmin()->get(route('admin.tax.report', ['month' => '2027-01']))->assertOk()->assertSee('data-line="business"', false);
        $this->assertSame(500.0, app(\App\Services\FinanceService::class)->profitAndLoss('2027-01')['income']['business'], 'income without the GST');
    }

    public function test_people_read_only_for_an_unpaid_fee_says_it_is_the_fee(): void
    {
        $this->setFeatures(['stock' => ['state' => 'on', 'price' => '200', 'billing' => 'monthly']]);
        $this->actingAs($this->shop)->post(route('seller.business.setup.store'), ['kind' => 'fishing']);
        $this->bill('2027-01-10');
        $this->bill('2027-01-25');
        $this->actingAs($this->shop)->from(route('seller.business.people.index'))->post(route('seller.business.people.store'), ['name' => 'Ali Boat'])
            ->assertSessionHas('error', 'This feature is read-only until its fee is paid. You can still see and download everything.');
    }

    public function test_the_earnings_page_shows_a_fee_waiting_in_a_payout_batch(): void
    {
        $this->setFeatures(['stock' => ['state' => 'on', 'price' => '150', 'billing' => 'monthly']]);
        $this->bill('2027-01-10');
        $payout = SellerPayout::create(['seller_id' => $this->shop->id, 'amount' => 500, 'status' => 'pending']);
        SellerAdjustment::whereKey(ShopFeatureCharge::sole()->seller_adjustment_id)->update(['payout_id' => $payout->id]);
        $this->actingAs($this->shop)->get(route('seller.earnings'))->assertOk()->assertSee('Business tools: Stock')->assertSee('In payout #'.$payout->id)
            ->assertDontSee('return deductions');
    }

    public function test_money_columns_hold_fourteen_digits(): void
    {
        $types = fn (string $table) => collect(\Illuminate\Support\Facades\Schema::getColumns($table))->pluck('type', 'name');
        $this->assertSame('decimal(14,2)', $types('shop_features')['price']);
        $this->assertSame('decimal(14,2)', $types('shop_feature_charges')['amount']);
        $this->assertSame('decimal(14,2)', $types('shop_feature_charges')['gst_amount']);
    }

    public function test_trade_connections_stay_free(): void
    {
        $this->asAdmin()->put(route('admin.business.save', $this->shop), ['features' => ['connections' => ['state' => 'on', 'price' => '100', 'billing' => 'monthly']]])
            ->assertSessionHasErrors('features.connections.price');
        $this->assertSame(0, ShopFeature::count());
        $this->asAdmin()->get(route('admin.business.shop', $this->shop))->assertOk()->assertDontSee('id="price-connections"', false);

        // Switched on free it is never charged, even with a price left on it from before
        $this->setFeatures(['connections' => ['state' => 'on']]);
        ShopFeature::where('feature', 'connections')->update(['price' => 100, 'billing' => 'monthly']);
        $this->assertSame(0, $this->bill('2027-02-10')['charged']);
        $this->assertStringNotContainsString('data-feature-price', $this->featureHtml($this->actingAs($this->shop)->get(route('seller.business.home'))->getContent(), 'connections'));
    }

    public function test_the_admin_form_says_what_off_means(): void
    {
        $this->asAdmin()->get(route('admin.business.shop', $this->shop))->assertOk()->assertSee('read-only for '.BusinessAccess::KEEP_DAYS.' days');
    }

    public function test_charges_by_month_cover_the_last_twelve_months_on_the_31st(): void
    {
        $this->setFeatures(['stock' => ['state' => 'on', 'price' => '100.10', 'billing' => 'monthly']]);
        $row = $this->stock();
        foreach (['2026-04-10' => 'paid', '2026-05-10' => 'due', '2027-03-10' => 'due'] as $from => $status) {
            ShopFeatureCharge::create(['shop_id' => $this->shop->id, 'shop_feature_id' => $row->id, 'feature' => 'stock', 'period_from' => $from, 'period_to' => Carbon::parse($from)->addMonth()->subDay()->toDateString(), 'amount' => '100.10', 'status' => $status, 'due_on' => $from]);
        }
        ShopFeatureCharge::create(['shop_id' => $this->shop->id, 'shop_feature_id' => $row->id, 'feature' => 'stock', 'period_from' => '2027-03-11', 'period_to' => '2027-04-10', 'amount' => '0.20', 'status' => 'due', 'due_on' => '2027-03-11']);

        Carbon::setTestNow('2027-03-31 09:00:00');
        $page = $this->asAdmin()->get(route('admin.business.index'))->assertOk()->getContent();
        $this->assertSame(1, preg_match('#data-charges-by-month>.*?</div>#s', $page, $m));
        $this->assertStringContainsString('Apr 2026', $m[0], 'twelve months back from the 31st still starts in April');
        $this->assertStringContainsString('paid MVR 100.10', $m[0]);
        $this->assertStringContainsString('due MVR 100.30', $m[0]);
    }

    public function test_shops_using_each_feature_counts_what_shops_really_have(): void
    {
        $other = fn (string $name) => $this->staffedShop($name);
        $put = fn (User $shop, array $features) => $this->asAdmin()->put(route('admin.business.save', $shop), ['features' => $features])->assertSessionHasNoErrors();
        // On (one on a trial); read-only by an admin; switched off a week ago (readable for 90 days); a suspended shop's
        $put($this->shop, ['stock' => ['state' => 'on', 'price' => '100', 'trial_until' => '2027-02-28']]);
        $put($b = $other('Reef Traders'), ['stock' => ['state' => 'read_only']]);
        $put($c = $other('Harbour Fish'), ['stock' => ['state' => 'on']]);
        $put($d = $other('Closed Shop'), ['stock' => ['state' => 'on'], 'buying' => ['state' => 'on']]);
        $put($e = $other('Long Gone'), ['stock' => ['state' => 'on']]);
        Carbon::setTestNow('2026-09-01 09:00:00');
        $put($e, ['stock' => ['state' => 'off']]);
        Carbon::setTestNow('2027-01-03 09:00:00');
        $put($c, ['stock' => ['state' => 'off']]);
        $d->forceFill(['status' => 'suspended'])->save();
        Carbon::setTestNow('2027-01-10 09:00:00');

        $page = $this->asAdmin()->get(route('admin.business.index'))->assertOk()->getContent();
        $usage = fn (string $key) => preg_match('#data-usage="'.$key.'">(.*?)</span>#s', $page, $m) ? trim(preg_replace('/\s+/', ' ', strip_tags($m[1]))) : null;
        $this->assertSame('1 on (1 on trial) · 2 read-only', $usage('stock'));
        $this->assertSame('1 on · 2 read-only', $usage('people'), 'people comes with any other feature');
        $this->assertSame('0 on', $usage('buying'), 'a suspended shop is not counted');
    }

    public function test_people_and_the_books_follow_the_paid_tools_not_free_trade_connections(): void
    {
        $this->setFeatures(['stock' => ['state' => 'on', 'price' => '200', 'billing' => 'monthly'], 'connections' => ['state' => 'on']]);
        $this->actingAs($this->shop)->post(route('seller.business.setup.store'), ['kind' => 'fishing'])->assertSessionHasNoErrors();
        $this->bill('2027-01-10');
        $this->bill('2027-01-25');

        // Stock is read-only for its unpaid fee; free trade connections do not keep people and the books open
        $this->assertSame([ShopFeature::READ_ONLY, ShopFeature::ON, ShopFeature::READ_ONLY], [BusinessAccess::state($this->shop, 'stock'), BusinessAccess::state($this->shop, 'connections'), BusinessAccess::state($this->shop, 'people')]);
        $fee = 'This feature is read-only until its fee is paid. You can still see and download everything.';
        $this->actingAs($this->shop)->from(route('seller.business.books'))->post(route('seller.business.books.close'), ['through' => '2027-01-20'])->assertSessionHas('error', $fee);
        $this->actingAs($this->shop)->from(route('seller.business.books'))->post(route('seller.business.books.accounts.store'), ['name' => 'Cash box'])->assertSessionHas('error', $fee);
        $this->actingAs($this->shop)->get(route('seller.business.people.index'))->assertOk();

        // A shop with trade connections only sets itself up once and accepts an invitation; its people list is read-only
        $resort = $this->staffedShop('Lagoon Resort Kitchen');
        $this->asAdmin()->put(route('admin.business.save', $resort), ['features' => ['connections' => ['state' => 'on']]])->assertSessionHasNoErrors();
        $this->assertSame(ShopFeature::READ_ONLY, BusinessAccess::state($resort, 'people'));
        $this->actingAs($resort)->post(route('seller.business.setup.store'), ['kind' => 'shop'])->assertRedirect(route('seller.business.people.index'));
        $this->actingAs($resort)->from(route('seller.business.people.index'))->post(route('seller.business.people.store'), ['name' => 'Ali'])
            ->assertSessionHas('error', 'This feature is read-only: you can see and download everything, but not change it.');
        $customer = BusinessContext::for($this->shop, fn () => \App\Business\Models\Party::query()->create(['name' => 'Lagoon Resort', 'is_customer' => true]));
        $this->actingAs($this->shop)->post(route('seller.business.connections.invite'), ['party_id' => $customer->id])->assertSessionHas('invite_url');
        $code = basename((string) session('invite_url'));
        $this->actingAs($resort)->post(route('seller.business.connections.accept', $code))->assertRedirect(route('seller.business.connections.index'));
        $this->assertSame(1, BusinessContext::for($resort, fn () => \App\Business\Models\Party::query()->where('is_supplier', true)->count()), 'the boat is in the resort\'s people as a supplier');
        $this->assertSame([], app(\App\Business\Services\BooksCheck::class)->problems());
    }
}
