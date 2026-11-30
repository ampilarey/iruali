<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Role;
use App\Models\SellerOrder;
use App\Models\Setting;
use App\Models\User;
use App\Services\FinanceService;
use App\Services\PayoutService;
use App\Support\OwnShop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * iruali's own shop (Admin → Settings; docs/ESIM_PLAN.md step 0): one shop marked as iruali itself.
 * No commission, no payouts, its sales are iruali's income, its invoices carry the company's GST
 * details, and customers see it marked.
 */
class OwnShopTest extends TestCase
{
    use RefreshDatabase;

    protected function shop(string $name): User
    {
        $user = User::factory()->create(['is_seller' => true, 'seller_approved' => true, 'business_name' => $name]);
        $user->roles()->attach(Role::firstOrCreate(['name' => 'seller'], ['display_name' => 'Seller'])->id);

        return $user;
    }

    /** A delivered, paid order of one item from the shop; returns the shop's part. */
    protected function sale(User $shop, float $price): SellerOrder
    {
        $order = Order::factory()->create(['payment_method' => 'bml', 'payment_status' => 'paid', 'paid_at' => now(), 'status' => 'pending', 'total_amount' => $price, 'voucher_discount' => 0, 'points_redeemed' => 0, 'points_redeemed_discount' => 0, 'shipping_amount' => 0]);
        $product = Product::factory()->create(['seller_id' => $shop->id, 'price' => $price, 'is_active' => true]);
        OrderItem::create(['order_id' => $order->id, 'product_id' => $product->id, 'quantity' => 1, 'price' => $price]);
        $part = SellerOrder::where('order_id', $order->id)->where('seller_id', $shop->id)->sole();
        app(\App\Services\GstService::class)->orderPaid($order);
        $part->refresh()->forceFill(['status' => 'delivered', 'delivered_at' => now()])->save();

        return $part->fresh();
    }

    public function test_an_admin_chooses_iruali_s_own_shop_and_only_an_approved_shop_can_be_it(): void
    {
        $admin = User::factory()->create(['two_factor_enabled' => true]);
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin'])->id);
        $own = $this->shop('iruali Direct');
        $this->actingAs($admin)->withSession(['2fa_passed' => true]);
        $required = ['loyalty_spend_per_point' => 10, 'referral_referrer_points' => 0, 'referral_referee_points' => 0]; // the form always sends these

        $this->get(route('admin.settings'))->assertOk()->assertSee('data-own-shop', false)->assertSee('iruali Direct');
        $this->assertNull(OwnShop::get());
        // A customer's account is not a shop
        $this->put(route('admin.settings.update'), $required + ['own_shop_id' => User::factory()->create()->id])->assertSessionHasErrors('own_shop_id');
        $this->put(route('admin.settings.update'), $required + ['own_shop_id' => $own->id])->assertSessionHasNoErrors();
        $this->assertTrue(OwnShop::is($own));
        $this->assertFalse(OwnShop::is($this->shop('Reef Goods')));
        $this->assertDatabaseHas('audit_logs', ['action' => 'settings.own_shop']);

        // A shop that is no longer approved stops being it
        $own->forceFill(['seller_approved' => false])->save();
        OwnShop::flush();
        $this->assertNull(OwnShop::get());
        $own->forceFill(['seller_approved' => true])->save();
        OwnShop::flush();
        // ...and "None" clears it
        $this->put(route('admin.settings.update'), $required + ['own_shop_id' => ''])->assertSessionHasNoErrors();
        $this->assertNull(OwnShop::get());
    }

    public function test_the_own_shop_pays_no_commission_is_never_paid_out_and_its_sales_are_iruali_s_income(): void
    {
        Setting::set(['default_commission_rate' => 10, 'gst_registered' => 1, 'gst_tin' => '1234567GST501', 'gst_rate' => 8, 'company_legal_name' => 'Iruali Supplies']);
        $own = $this->shop('iruali Direct');
        $vendor = $this->shop('Reef Goods');
        Setting::set(['own_shop_id' => $own->id]);
        OwnShop::flush();

        $this->assertSame(0.0, $own->effectiveCommissionRate());
        $this->assertSame(10.0, $vendor->effectiveCommissionRate());

        $ownPart = $this->sale($own, 108);
        $vendorPart = $this->sale($vendor, 100);
        $this->assertSame(0.0, (float) $ownPart->commission_amount);
        $this->assertSame(10.0, (float) $vendorPart->commission_amount);
        // Its invoice carries the company's name and GST number from Admin → Settings
        $this->assertSame('1234567GST501', $ownPart->gst_tin);
        $this->assertSame('Iruali Supplies', $ownPart->gst_business_name);
        $this->assertTrue((bool) $ownPart->gst_registered);

        // Nothing is owed or payable to it; the vendor is as before
        $payouts = app(PayoutService::class);
        $this->assertSame(0.0, $payouts->balances($own)['available']);
        $this->assertNotNull($payouts->payoutBlockedReason($own));
        $all = $payouts->balancesForAll();
        $this->assertArrayNotHasKey($own->id, $all);
        $this->assertSame(90.0, $all[$vendor->id]['available']);
        $this->assertFalse($payouts->batchCandidates()->contains(fn ($row) => $row['seller']->id === $own->id));
        $this->assertNull($payouts->createPayout($own, null, 'x', null, null));

        // Finance: MVR 108 with 8% GST inside = MVR 100 of iruali's own income, next to the commission
        $pnl = app(FinanceService::class)->profitAndLoss(now()->format('Y-m'));
        $this->assertSame(100.0, $pnl['income']['own_shop']);
        $this->assertGreaterThan(0, $pnl['income']['commission']);
        $this->assertSame(round($pnl['income']['own_shop'] + $pnl['income']['commission'] + $pnl['income']['delivery'], 2), $pnl['income_total']);
    }

    public function test_customers_see_the_own_shop_marked_and_its_owner_sees_why_there_are_no_payouts(): void
    {
        $own = $this->shop('iruali Direct');
        $vendor = $this->shop('Reef Goods');
        Setting::set(['own_shop_id' => $own->id]);
        OwnShop::flush();
        $mine = Product::factory()->create(['seller_id' => $own->id, 'is_active' => true, 'stock_quantity' => 5]);
        $theirs = Product::factory()->create(['seller_id' => $vendor->id, 'is_active' => true, 'stock_quantity' => 5]);

        $this->get(route('products.show', $mine))->assertOk()->assertSee('data-own-shop', false);
        $this->get(route('products.show', $theirs))->assertOk()->assertDontSee('data-own-shop', false);
        $this->actingAs($own)->get(route('seller.earnings'))->assertOk()->assertSee('data-own-shop-note', false);
        $this->actingAs($vendor)->get(route('seller.earnings'))->assertOk()->assertDontSee('data-own-shop-note', false);

        // Gift cards are sold by it
        $this->assertSame($own->id, app(\App\Services\GiftCardService::class)->product()->seller_id);
    }
}
