<?php

namespace Tests\Feature\Business;

use App\Business\Billing\BusinessBilling;
use App\Business\Billing\ShopFeature;
use App\Business\Billing\ShopFeatureCharge;
use App\Business\Services\BooksCheck;
use App\Business\Support\BusinessContext;
use App\Models\Role;
use App\Models\User;
use App\Services\PayoutService;
use App\Support\AdminInbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Concerns\ActsAsShopStaff;
use Tests\TestCase;

/**
 * From the final review of Business tools fees: a shop asking to switch on a read-only tool reaches the
 * admin inbox and list; a fee taken by a payout turns its tool on as soon as the payout is paid; the
 * seller page's "next charge" is the day BusinessBilling really charges next.
 */
class FinalBillingTest extends TestCase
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

        // A page behind business:stock, standing in for the stock pages
        Route::middleware(['web', 'auth', 'role:seller', 'business:stock'])->group(function () {
            Route::get('/seller/business/test-stock', fn () => 'stock page');
            Route::post('/seller/business/test-stock', fn () => 'saved');
        });
    }

    protected function tearDown(): void
    {
        BusinessContext::clear();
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

    /** @return array<string, int> */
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

    protected function feature(string $key): ShopFeature
    {
        return ShopFeature::where('shop_id', $this->shop->id)->where('feature', $key)->sole();
    }

    /** One tool's row on the seller's Business tools page */
    protected function sellerRow(string $key): string
    {
        $page = $this->actingAs($this->shop)->get(route('seller.business.home'))->assertOk()->getContent();
        $this->assertSame(1, preg_match('#<li[^>]*data-business-feature="'.$key.'".*?</li>#s', $page, $m), "no {$key} on the page");

        return $m[0];
    }

    protected function assertBooksAddUp(): void
    {
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(BooksCheck::class)->problems()));
    }

    /** The shop has MVR 900 of delivered earnings waiting to be paid out, and a bank account */
    protected function earnings(): void
    {
        $this->shop->bankAccount()->create(['bank' => 'bml', 'account_name' => 'Catch N Go', 'account_number' => '7730000000001']);
        $order = \App\Models\Order::factory()->create(['status' => 'delivered', 'payment_status' => 'paid']);
        \App\Models\SellerOrder::create(['order_id' => $order->id, 'seller_id' => $this->shop->id, 'status' => 'delivered', 'subtotal' => 1000, 'commission_rate' => 10, 'commission_amount' => 100, 'seller_earnings' => 900]);
    }

    /** Stock on at MVR 150 a month from 10 January; its fee unpaid, so read-only from 25 January */
    protected function stockHeldForItsFee(): void
    {
        $this->setFeatures(['stock' => ['state' => 'on', 'price' => '150', 'billing' => 'monthly']]);
        $this->bill('2027-01-10');
        $this->assertSame(1, $this->bill('2027-01-25')['paused']);
        $this->assertSame(ShopFeature::READ_ONLY, $this->feature('stock')->state);
    }

    // final-12

    public function test_asking_to_switch_on_a_read_only_tool_reaches_the_admin_inbox_and_list(): void
    {
        $this->setFeatures(['buying' => ['state' => 'read_only', 'price' => '80', 'billing' => 'monthly']]);
        $this->assertSame(0, $this->inbox('business_requests'));
        $this->assertStringContainsString('Ask iruali to switch this on', $this->sellerRow('buying'));

        $this->actingAs($this->shop)->post(route('seller.business.ask', 'buying'))->assertSessionHas('success', 'Thank you. iruali will look at your request and let you know.');
        $row = $this->feature('buying');
        $this->assertSame(ShopFeature::READ_ONLY, $row->state);
        $this->assertNotNull($row->asked_at);
        $this->assertStringContainsString('data-feature-asked', $this->sellerRow('buying'));

        // The admin is told, and the list marks the tool asked for
        $this->assertSame(1, $this->inbox('business_requests'));
        $this->asAdmin()->get(route('admin.business.index'))->assertOk()->assertSee('Buying (asked 10 Jan)');
        $this->asAdmin()->get(route('admin.business.shop', $this->shop))->assertOk()->assertSee('data-asked', false);

        // Switched on: asked and answered
        $this->setFeatures(['buying' => ['state' => 'on', 'price' => '80', 'billing' => 'monthly']]);
        $this->assertNull($row->fresh()->asked_at);
        $this->assertSame(0, $this->inbox('business_requests'));
        $this->asAdmin()->get(route('admin.business.index'))->assertOk()->assertDontSee('(asked');
        $this->assertBooksAddUp();
    }

    public function test_saving_other_tools_does_not_answer_an_ask_for_a_read_only_tool(): void
    {
        $this->setFeatures(['buying' => ['state' => 'read_only', 'price' => '80', 'billing' => 'monthly']]);
        $this->actingAs($this->shop)->post(route('seller.business.ask', 'buying'))->assertSessionHas('success');

        // The admin's form sends every tool: stock is switched on, buying is left read-only as it was
        $this->setFeatures([
            'stock' => ['state' => 'on', 'price' => '150', 'billing' => 'monthly'],
            'buying' => ['state' => 'read_only', 'price' => '80', 'billing' => 'monthly'],
        ]);
        $this->assertNotNull($this->feature('buying')->asked_at, 'buying was not answered');
        $this->assertSame(1, $this->inbox('business_requests'));

        // Its state changed: answered
        $this->setFeatures(['buying' => ['state' => 'on', 'price' => '80', 'billing' => 'monthly']]);
        $this->assertNull($this->feature('buying')->asked_at);
        $this->assertSame(0, $this->inbox('business_requests'));
        $this->assertBooksAddUp();
    }

    // final-13

    public function test_a_fee_taken_by_a_payout_turns_its_tool_on_at_once_without_opening_the_overview(): void
    {
        $this->earnings();
        $this->stockHeldForItsFee();
        $this->actingAs($this->shop)->post('/seller/business/test-stock')->assertRedirect();

        // 26 January: the admin pays the shop; the payout takes the fee
        Carbon::setTestNow('2027-01-26 10:00:00');
        $payout = app(PayoutService::class)->createPayout($this->shop, null, 'TRX-9', null, $this->admin);
        $this->assertSame(['paid', '750.00'], [$payout?->status, $payout?->fresh()?->amount]);

        // Straight to a stock page, without the Business tools overview
        $this->actingAs($this->shop)->post('/seller/business/test-stock')->assertOk();
        $charge = ShopFeatureCharge::sole();
        $this->assertSame(['paid', 'payout', '2027-01-26'], [$charge->status, $charge->paid_by, $charge->paid_on?->toDateString()]);
        $this->assertSame([ShopFeature::ON, null], [$this->feature('stock')->state, $this->feature('stock')->held_at]);
        $this->assertBooksAddUp();
    }

    public function test_a_fee_in_a_payout_batch_turns_its_tool_on_when_the_batch_is_paid(): void
    {
        $this->earnings();
        $this->stockHeldForItsFee();

        Carbon::setTestNow('2027-01-26 10:00:00');
        $payouts = app(PayoutService::class);
        $batch = $payouts->createBatch([$this->shop->id], $this->admin);
        $this->assertNotNull($batch);
        $this->actingAs($this->shop)->post('/seller/business/test-stock')->assertRedirect(); // waiting in the batch: not paid yet
        $this->assertSame(ShopFeatureCharge::DUE, ShopFeatureCharge::sole()->status);

        Carbon::setTestNow('2027-01-27 11:00:00');
        $this->assertTrue($payouts->markBatchPaid($batch, 'BML-BULK-1', now(), $this->admin));
        $this->actingAs($this->shop)->post('/seller/business/test-stock')->assertOk();
        $this->assertSame([ShopFeatureCharge::PAID, '2027-01-27'], [ShopFeatureCharge::sole()->status, ShopFeatureCharge::sole()->paid_on?->toDateString()]);
        $this->assertSame(ShopFeature::ON, $this->feature('stock')->state);

        // The month it paid for runs to 9 February: charged next on 10 February, as the page says
        $this->assertStringContainsString('next charge 10 Feb 2027', $this->sellerRow('stock'));
        $this->assertSame(0, $this->bill('2027-01-28')['charged']);
        $this->assertSame(1, $this->bill('2027-02-10')['charged']);
        $this->assertSame('2027-02-10', ShopFeatureCharge::latest('id')->first()->period_from->toDateString());
        $this->assertBooksAddUp();
    }
}
