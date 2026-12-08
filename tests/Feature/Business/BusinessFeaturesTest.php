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

        // Three days before: a warning, once
        $this->assertSame(1, $this->bill('2027-01-21')['warned']);
        $this->assertSame(0, $this->bill('2027-01-22')['warned']);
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

        // A paused feature is still the shop's: the next month is charged too
        $this->assertSame(1, $this->bill('2027-02-10')['charged']);

        // The admin records a transfer for the first month: the second is not overdue yet, so it is on again
        $this->asAdmin()->post(route('admin.business.charges.transfer', $charge), ['reference' => 'BML 12345'])->assertSessionHasNoErrors();
        $charge->refresh();
        $this->assertSame(['paid', 'transfer', 'BML 12345', '2027-02-10'], [$charge->status, $charge->paid_by, $charge->reference, $charge->paid_on->toDateString()]);
        $this->assertNull($charge->seller_adjustment_id);
        $this->assertSame(1, SellerAdjustment::count(), 'the paid month is no longer taken from the payout');
        $this->assertSame([ShopFeature::ON, null], [$this->stock()->state, $this->stock()->held_at]);
        $this->assertMatchesRegularExpression('/^INV-B-\d{6}$/', (string) $charge->receipt_number);
        $this->actingAs($this->shop)->post('/seller/business/test-stock')->assertOk();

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

        // Free from 10 January; a price from 1 June: June is the first month charged, not the months it was free
        $this->setFeatures(['stock' => ['state' => 'on', 'price' => '0']]);
        $this->bill('2027-05-31');
        Carbon::setTestNow('2027-06-01 09:00:00');
        $this->setFeatures(['stock' => ['state' => 'on', 'price' => '150', 'billing' => 'monthly']]);
        $this->bill('2027-06-01');
        $this->assertSame(['2027-06-01 150.00'], $periods());

        // Switched off on 20 June, on again on 5 September: nothing for the months it was off
        Carbon::setTestNow('2027-06-20 09:00:00');
        $this->setFeatures(['stock' => ['state' => 'off', 'price' => '150', 'billing' => 'monthly']]);
        $this->assertSame(0, $this->bill('2027-08-15')['charged']);
        Carbon::setTestNow('2027-09-05 09:00:00');
        $this->setFeatures(['stock' => ['state' => 'on', 'price' => '150', 'billing' => 'monthly']]);
        $this->bill('2027-09-05');
        $this->assertSame(['2027-06-01 150.00', '2027-09-05 150.00'], $periods());

        // Off and on again inside the month already charged (5 Sep – 4 Oct): not charged twice for it
        Carbon::setTestNow('2027-09-10 09:00:00');
        $this->setFeatures(['stock' => ['state' => 'off', 'price' => '150', 'billing' => 'monthly']]);
        Carbon::setTestNow('2027-09-20 09:00:00');
        $this->setFeatures(['stock' => ['state' => 'on', 'price' => '150', 'billing' => 'monthly']]);
        $this->assertSame(0, $this->bill('2027-09-20')['charged']);
        $this->assertSame(1, $this->bill('2027-10-05')['charged']);
        $this->assertSame('2027-10-05 150.00', last($periods()));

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
}
