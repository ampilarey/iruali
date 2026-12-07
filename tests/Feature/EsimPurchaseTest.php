<?php

namespace Tests\Feature;

use App\Models\EsimLocation;
use App\Models\EsimOrder;
use App\Models\EsimPackage;
use App\Models\Order;
use App\Models\Role;
use App\Models\SellerOrder;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\EsimFailed;
use App\Notifications\EsimReady;
use App\Notifications\NewSellerOrder;
use App\Services\Esim\EsimProvisioner;
use App\Services\PaymentService;
use App\Services\ReturnService;
use App\Support\OwnShop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Travel eSIMs, step 2 (docs/ESIM_PLAN.md): the /esim pages, buying a plan (as a guest or signed
 * in), the eSIM bought from eSIM Access once the order is paid, the QR code on the order page, and
 * what happens when it cannot be issued.
 */
class EsimPurchaseTest extends TestCase
{
    use RefreshDatabase;

    protected User $shop;

    protected EsimPackage $plan;

    /** What eSIM Access answers: the error code for an order (null: accepted), and for "is it ready?" */
    protected ?string $orderError = null;

    protected ?string $queryError = null;

    protected int $currentPrice = 20000;

    /** iruali's balance at eSIM Access (1/10,000 USD) */
    protected int $balance = 500000;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->enableBml();
        Http::fake(function ($request) {
            $url = $request->url();
            if (! str_contains($url, 'api.esimaccess.com')) {
                return null;
            }
            $error = fn (string $code) => Http::response(['success' => false, 'errorCode' => $code, 'errorMsg' => 'Error '.$code, 'obj' => null]);

            return match (true) {
                str_contains($url, '/esim/order') => $this->orderError ? $error($this->orderError) : Http::response(['success' => true, 'obj' => ['orderNo' => 'B26120100001', 'transactionId' => $request['transactionId']]]),
                str_contains($url, '/esim/query') => $this->queryError ? $error($this->queryError) : Http::response(['success' => true, 'obj' => ['esimList' => [[
                    'esimTranNo' => '26120100009', 'orderNo' => 'B26120100001', 'iccid' => '8943108170000775671', 'ac' => 'LPA:1$rsp-eu.redteamobile.com$43DE23C67EE747BCAD6B63E8B67B261F',
                    'qrCodeUrl' => 'https://p.qrsim.net/abc.png', 'smdpStatus' => 'RELEASED', 'esimStatus' => 'GOT_RESOURCE', 'expiredTime' => '2027-05-29T18:34:17+0000', 'totalVolume' => 1073741824,
                ]]]]),
                str_contains($url, '/balance/query') => Http::response(['success' => true, 'obj' => ['balance' => $this->balance]]),
                str_contains($url, '/package/list') => Http::response(['success' => true, 'obj' => ['packageList' => [['packageCode' => 'IN1', 'slug' => 'IN_1_7', 'price' => $this->currentPrice, 'currencyCode' => 'USD']]]]),
                default => $error('000001'),
            };
        });

        $this->shop = User::factory()->create(['is_seller' => true, 'seller_approved' => true, 'business_name' => 'iruali Direct']);
        $this->shop->roles()->attach(Role::firstOrCreate(['name' => 'seller'], ['display_name' => 'Seller'])->id);
        Setting::set([
            'own_shop_id' => $this->shop->id, 'esim_enabled' => 1, 'esim_usd_rate' => 16, 'esim_margin_percent' => 25, 'esim_round_to' => 1, 'esim_featured' => 'IN',
            'esim_access_code' => Crypt::encryptString('ACCESS-CODE-1'), 'esim_secret_key' => Crypt::encryptString('SECRET-KEY-1'),
        ]);
        OwnShop::flush();

        (new EsimLocation)->forceFill(['code' => 'IN', 'name' => 'India', 'type' => 1])->save();
        $this->plan = $this->package('IN1', 'IN_1_7', 'India 1GB 7Days', 20000); // USD 2.00 → MVR 32 cost, MVR 40 price
    }

    protected function package(string $code, string $slug, string $name, int $price, array $extra = []): EsimPackage
    {
        $package = new EsimPackage;
        $package->forceFill($extra + ['package_code' => $code, 'slug' => $slug, 'name' => $name, 'location_code' => 'IN', 'location' => 'IN', 'price' => $price, 'volume' => 1073741824, 'duration' => 7, 'data_type' => 1, 'active_type' => 2, 'support_topup_type' => 2, 'speed' => '4G/5G', 'networks' => [['country' => 'India', 'operators' => [['name' => 'Airtel', 'type' => '5G']]]]])->save();

        return $package;
    }

    /** A guest buys the plan and BML confirms the payment. */
    protected function paidEsim(?User $buyer = null): EsimOrder
    {
        $request = $buyer ? $this->actingAs($buyer) : $this;
        $request->post(route('esim.buy', 'in'), ['package' => $this->plan->id, 'name' => 'Hawwa Ali', 'email' => 'hawwa@example.mv', 'phone' => '7771234', 'confirm_contact' => '1', 'agree' => '1'])
            ->assertRedirect('https://pay.bml.test/txn_test');
        $esim = EsimOrder::latest('id')->first();
        app(PaymentService::class)->confirm($esim->order);

        return $esim->fresh();
    }

    public function test_the_esim_pages_are_closed_until_selling_is_switched_on_except_to_an_admin(): void
    {
        Setting::set(['esim_enabled' => 0]);
        $this->get(route('esim'))->assertNotFound();
        $this->get(route('esim.show', 'in'))->assertNotFound();
        $this->get(route('home'))->assertOk()->assertDontSee(route('esim'), false);

        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin'])->id);
        $this->actingAs($admin)->get(route('esim'))->assertOk()->assertSee('Preview');
        auth()->logout();

        Setting::set(['esim_enabled' => 1]);
        $this->package('IND', 'IN_1_Daily', 'India 1GB/Day', 10000, ['data_type' => 2]); // daily plans are not sold yet
        $this->package('INOFF', 'IN_9_30', 'India 9GB 30Days', 90000, ['enabled' => false]);
        $this->get(route('esim'))->assertOk()->assertSee('India')->assertSee(route('esim.show', 'in'), false)->assertDontSee('Preview');
        $this->get(route('esim.show', 'in'))->assertOk()->assertSee('eSIM for India')->assertSee('1 GB')->assertSee('MVR 40.00')->assertSee('Airtel')
            ->assertDontSee('MVR 20.00')->assertDontSee('data-esim-plan="'.EsimPackage::where('package_code', 'INOFF')->value('id').'"', false);
        // The picker is built from each plan's own row (network, data, days, price), which still posts without JavaScript
        // Shared from the page (and the eSIM home page), like a product
        $this->get(route('esim.show', 'in'))->assertSee('data-share-esim', false)->assertSee('data-share-url="'.route('esim.show', 'in').'"', false)->assertSee('data-share-title="eSIM for India · iruali"', false);
        $this->get(route('esim'))->assertOk()->assertSee('data-share-url="'.route('esim').'"', false);
        $this->get(route('esim.show', 'in'))->assertSee('data-esim-picker', false)->assertSee('data-esim-summary', false)
            ->assertSee('data-net="Airtel" data-vol="1073741824" data-vol-label="1 GB" data-days="7"', false)->assertSee('data-price="MVR 40.00"', false);
        $this->get(route('esim.show', 'zz'))->assertNotFound();
        // The landing page: a flag for each country, the count, how it works and the way to My eSIMs
        $this->get(route('esim'))->assertSee("\u{1F1EE}\u{1F1F3}")->assertSee('1 country')->assertSee('id="esim-how"', false)->assertSee('data-esim-more', false)->assertSee('Show all 1 countries')->assertSee(route('account.esims'), false);
        $this->get(route('home'))->assertSee(route('esim'), false)->assertSee('data-esim-link', false); // in the menus, not only the footer
    }

    public function test_the_hidden_product_behind_esim_orders_is_not_listed_or_approved_as_a_product(): void
    {
        $product = app(\App\Services\Esim\EsimOrderService::class)->product();
        $admin = User::factory()->create(['two_factor_enabled' => true]);
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin'])->id);

        $this->actingAs($admin)->withSession(['2fa_passed' => true])->get(route('admin.products'))->assertOk()
            ->assertViewHas('products', fn ($list) => ! $list->contains('id', $product->id));
        $this->post(route('admin.products.approve', $product->id))->assertNotFound();
        $this->assertFalse(\App\Models\Product::notSystem()->whereKey($product->id)->exists());
        $this->assertTrue($product->isSystem());
        $this->assertFalse((bool) $product->fresh()->is_active);
    }

    public function test_a_guest_buys_a_plan_pays_and_gets_the_qr_code_on_the_order_page(): void
    {
        // Nothing is created without the tick box, a plan, or the guest's details
        $this->post(route('esim.buy', 'in'), ['package' => $this->plan->id, 'name' => 'Hawwa', 'email' => 'hawwa@example.mv', 'phone' => '7771234'])->assertSessionHasErrors('agree');
        $this->post(route('esim.buy', 'in'), ['package' => $this->plan->id, 'agree' => '1'])->assertSessionHasErrors(['name', 'email', 'phone', 'confirm_contact']);
        $this->assertSame(0, Order::count());

        $this->post(route('esim.buy', 'in'), ['package' => $this->plan->id, 'name' => 'Hawwa Ali', 'email' => 'Hawwa@Example.mv', 'phone' => '7771234', 'confirm_contact' => '1', 'agree' => '1'])
            ->assertRedirect('https://pay.bml.test/txn_test');
        $esim = EsimOrder::sole();
        $order = $esim->order;
        $this->assertSame(['awaiting_payment', '40.00', 20000, '32.00', 'IN_1_7', 'India'], [$esim->status, (string) $esim->price, $esim->cost_units, (string) $esim->cost, $esim->slug, $esim->location_name]);
        $this->assertSame([null, 'hawwa@example.mv', 'Hawwa Ali', 'bml', 40.0, 0.0], [$order->user_id, $order->guest_email, $order->guest_name, $order->payment_method, (float) $order->total_amount, (float) $order->shipping_amount]);
        // The order's seller is iruali's own shop, with no commission
        $part = SellerOrder::where('order_id', $order->id)->sole();
        $this->assertSame([$this->shop->id, 0.0], [$part->seller_id, (float) $part->commission_amount]);
        // Nothing is bought from eSIM Access before the payment
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/esim/order'));

        app(PaymentService::class)->confirm($order);
        $esim->refresh();
        $this->assertSame(['ready', 'B26120100001', '26120100009', '8943108170000775671'], [$esim->status, $esim->provider_order_no, $esim->esim_tran_no, $esim->iccid]);
        $this->assertSame('LPA:1$rsp-eu.redteamobile.com$43DE23C67EE747BCAD6B63E8B67B261F', $esim->activation_code);
        $this->assertStringNotContainsString('43DE23C67EE7', (string) \Illuminate\Support\Facades\DB::table('esim_orders')->value('activation_code'), 'kept encrypted');
        Http::assertSent(fn ($r) => str_contains($r->url(), '/esim/order') && $r['transactionId'] === $esim->transaction_id
            && $r['packageInfoList'][0] === ['packageCode' => 'IN_1_7', 'count' => 1, 'price' => 20000] && $r['amount'] === 20000);

        // The order is finished (nothing to pack), the guest is emailed, and no shop is asked to pack anything
        $order->refresh();
        $this->assertSame(['delivered', 'paid', 'delivered'], [$order->status, $order->payment_status, $part->fresh()->status]);
        // ...and an account was made for them with what they typed, nothing of it proven and nobody signed in
        $account = User::where('email', 'hawwa@example.mv')->sole();
        $this->assertSame(['Hawwa Ali', '+9607771234', null, null, true, $account->id], [$account->name, $account->phone, $account->phone_verified_at, $account->email_verified_at, $account->provisional_at !== null, $order->user_id]);
        $this->assertGuest();
        Notification::assertSentTo($account, EsimReady::class);
        Notification::assertNotSentTo($this->shop, NewSellerOrder::class);

        // The guest's signed link shows the QR code and the codes to type in; nobody else's link does
        $page = $this->get($order->guestUrl())->assertOk()->assertSee('data-esim="ready"', false)->assertSee('data-esim-qr', false)->assertSee('<svg', false)
            ->assertSee('rsp-eu.redteamobile.com')->assertSee('43DE23C67EE747BCAD6B63E8B67B261F')->assertSee('8943108170000775671');
        $this->assertStringNotContainsString('p.qrsim.net', $page->getContent(), 'the QR is drawn here, not loaded from another site');
        $this->get(route('orders.show', $order))->assertRedirect(route('login'));

        // A second confirmation (the webhook after the return) buys nothing more
        app(PaymentService::class)->confirm($order->fresh());
        app(EsimProvisioner::class)->advance($esim->fresh());
        $this->assertSame(1, Http::recorded(fn ($r) => str_contains($r->url(), '/esim/order'))->count());
        // It cannot be sent back, and the finished order cannot simply be cancelled
        $this->assertFalse(app(\App\Services\OrderService::class)->canTransition($order->fresh(), 'cancelled'));
    }

    public function test_a_signed_in_customer_waits_on_the_order_page_while_the_esim_is_prepared(): void
    {
        $customer = User::factory()->create(['email' => 'ali@example.mv']);
        $this->queryError = '200010'; // eSIM Access is still preparing it
        $esim = $this->paidEsim($customer);
        $order = $esim->order;
        $this->assertSame(['ordering', 'B26120100001', null], [$esim->status, $esim->provider_order_no, $esim->activation_code]);
        $this->assertSame($customer->id, $order->user_id);
        $this->get(route('orders.show', $order))->assertOk()->assertSee('data-esim="ordering"', false)->assertSee('data-esim-waiting', false)->assertDontSee('data-esim-qr', false);
        $this->assertMatchesRegularExpression('/<script nonce="[^"]+">\s*\(function \(\) \{\s*var box = document.querySelector\(\'\[data-esim-waiting\]\'\)/', $this->get(route('orders.show', $order))->getContent()); // the inline script carries the page's nonce

        // The page asks; still preparing
        $this->postJson(route('esim.status', $order))->assertOk()->assertJson(['status' => 'ordering', 'done' => false]);
        // Someone else cannot ask about this order
        $this->actingAs(User::factory()->create())->postJson(route('esim.status', $order))->assertNotFound();

        // Now it is ready: the page's next check fetches it, without ordering a second time
        $this->queryError = null;
        $this->actingAs($customer)->postJson(route('esim.status', $order))->assertOk()->assertJson(['status' => 'ready', 'done' => true]);
        $this->assertSame(1, Http::recorded(fn ($r) => str_contains($r->url(), '/esim/order'))->count());
        Notification::assertSentTo($customer, EsimReady::class);
        $this->get(route('orders.show', $order))->assertSee('data-esim-qr', false)->assertDontSee('data-esim-waiting', false);

        // A travel eSIM is not something that can be returned
        $this->assertFalse(app(ReturnService::class)->canRequest(SellerOrder::where('order_id', $order->id)->sole(), $customer));
    }

    public function test_when_the_balance_is_empty_the_order_is_cancelled_the_refund_raised_and_everyone_told(): void
    {
        $this->orderError = '200007';
        $esim = $this->paidEsim();
        $order = $esim->order->fresh();

        $this->assertSame('failed', $esim->status);
        $this->assertStringContainsString('balance is too low', (string) $esim->failure);
        $this->assertSame(['cancelled', 'due', 40.0], [$order->status, $order->refund_status, (float) $order->refund_amount]);
        Notification::assertSentTo(User::where('email', 'hawwa@example.mv')->sole(), EsimFailed::class);
        Notification::assertNotSentTo($this->shop, NewSellerOrder::class);
        $this->get($order->guestUrl())->assertOk()->assertSee('data-esim="failed"', false)->assertDontSee('data-esim-qr', false);
    }

    public function test_a_plan_whose_wholesale_price_changed_is_bought_at_the_new_cost_only_if_it_is_still_covered(): void
    {
        // The price rose a little (USD 2.00 → 2.40 = MVR 38.40, still under the MVR 40 paid): bought at the new cost
        $this->orderError = '200005';
        $this->currentPrice = 24000;
        $esim = $this->paidEsim();
        $this->assertSame(['ordering', 24000, '38.40'], [$esim->status, $esim->cost_units, (string) $esim->cost]);
        $this->orderError = null;
        $esim = app(EsimProvisioner::class)->advance($esim);
        $this->assertSame('ready', $esim->status);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/esim/order') && $r['amount'] === 24000);
        $this->assertSame(24000, $this->plan->fresh()->price);
    }

    public function test_a_plan_whose_wholesale_price_rose_past_what_the_customer_paid_is_not_bought(): void
    {
        // USD 2.00 → 3.00 = MVR 48, more than the MVR 40 paid: refunded, never sold at a loss
        $this->orderError = '200005';
        $this->currentPrice = 30000;
        $esim = $this->paidEsim();
        $this->assertSame('failed', $esim->status);
        $this->assertStringContainsString('USD 3.00', (string) $esim->failure);
        $this->assertSame(['cancelled', 'due'], [$esim->order->fresh()->status, $esim->order->fresh()->refund_status]);
        $this->assertNull($esim->provider_order_no);
    }

    public function test_an_esim_that_never_arrives_is_given_up_and_refunded_after_half_an_hour(): void
    {
        $this->queryError = '200010';
        $esim = $this->paidEsim();
        $this->assertSame('ordering', $esim->status);

        // The safety net keeps trying each minute
        $this->travel(5)->minutes();
        $this->artisan('esim:provision')->assertSuccessful();
        $this->assertSame('ordering', $esim->fresh()->status);

        $this->travel(31)->minutes();
        $this->artisan('esim:provision')->assertSuccessful();
        $esim->refresh();
        $this->assertSame('failed', $esim->status);
        $this->assertStringContainsString('B26120100001', (string) $esim->failure); // the team can chase it with eSIM Access
        $this->assertSame('due', $esim->order->fresh()->refund_status);
    }

    public function test_an_order_left_unpaid_buys_nothing_and_its_esim_is_dropped_when_it_is_cancelled(): void
    {
        $this->post(route('esim.buy', 'in'), ['package' => $this->plan->id, 'name' => 'Hawwa Ali', 'email' => 'hawwa@example.mv', 'phone' => '7771234', 'confirm_contact' => '1', 'agree' => '1']);
        $esim = EsimOrder::sole();
        $this->get($esim->order->guestUrl())->assertOk()->assertDontSee('data-esim=', false);

        $this->assertTrue(app(\App\Services\OrderService::class)->updateOrderStatus($esim->order, 'cancelled'));
        $this->assertSame('cancelled', $esim->fresh()->status);
        app(EsimProvisioner::class)->advance($esim->fresh());
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/esim/order'));
    }

    public function test_a_sale_shows_the_usual_price_crossed_out_and_never_sells_under_the_cost(): void
    {
        // The plan: USD 2.00 at 16 = MVR 32 cost, 25% margin = MVR 40
        Setting::set(['esim_sale_percent' => 10]);
        $this->get(route('esim.show', 'in'))->assertOk()->assertSee('data-price="MVR 36.00" data-was="MVR 40.00" data-off="10% off"', false);
        $this->get(route('esim'))->assertSee('data-esim-sale', false)->assertSee('Sale: up to 10% off every plan');
        Setting::set(['esim_sale_percent' => 90]); // deeper than the margin: the cost is the floor
        $pricing = app(\App\Services\Esim\EsimPricing::class);
        $this->assertSame([40.0, 32.0], [$pricing->listPrice($this->plan), $pricing->price($this->plan)]);
        // The badge then says what the plan really gets, and Admin warns that the sale has eaten the margin
        $this->assertSame(20, $pricing->offPercent($this->plan));
        $this->assertTrue(\App\Services\Esim\EsimPricing::saleEatsMargin());
        // A price that does not divide evenly is rounded down, so the plan gets at least the sale shown
        Setting::set(['esim_sale_percent' => 12, 'esim_margin_percent' => 50]); // MVR 48, less 12% = 42.24
        $this->assertSame([48.0, 42.0, 12], [$pricing->listPrice($this->plan), $pricing->price($this->plan), $pricing->offPercent($this->plan)]);
        $this->assertFalse(\App\Services\Esim\EsimPricing::saleEatsMargin());
        Setting::set(['esim_margin_percent' => 25]);
        Setting::set(['esim_sale_percent' => 0]);
        $this->get(route('esim.show', 'in'))->assertSee('data-price="MVR 40.00" data-was="" data-off=""', false);
        $this->get(route('esim'))->assertDontSee('data-esim-sale', false);
    }

    public function test_a_promo_code_marked_for_esims_comes_off_the_price_and_other_vouchers_do_not_work(): void
    {
        $esimCode = \App\Models\Voucher::create(['code' => 'FLY10', 'type' => 'percent', 'amount' => 10, 'is_active' => true, 'for_esim' => true, 'max_uses' => 1]);
        \App\Models\Voucher::create(['code' => 'SHOP10', 'type' => 'percent', 'amount' => 10, 'is_active' => true]);
        $buy = fn (string $code) => $this->post(route('esim.buy', 'in'), ['package' => $this->plan->id, 'name' => 'Hawwa Ali', 'email' => 'hawwa@example.mv', 'phone' => '7771234', 'confirm_contact' => '1', 'agree' => '1', 'promo' => $code]);

        // "Apply" says what it takes off, and uses nothing up
        $this->postJson(route('esim.promo', 'in'), ['package' => $this->plan->id, 'promo' => 'fly10'])->assertOk()->assertJson(['ok' => true, 'discount' => 'MVR 4.00', 'total' => 'MVR 36.00']);
        $this->postJson(route('esim.promo', 'in'), ['package' => $this->plan->id, 'promo' => 'SHOP10'])->assertStatus(422)->assertJson(['ok' => false]);
        $this->assertSame(0, $esimCode->fresh()->used_count);

        // An ordinary voucher is refused at payment, with nothing ordered
        $buy('SHOP10')->assertSessionHasErrors('promo');
        $this->assertSame(0, EsimOrder::count());

        $buy('FLY10')->assertRedirect('https://pay.bml.test/txn_test');
        $esim = EsimOrder::sole();
        $order = $esim->order;
        $this->assertSame([36.0, 4.0, 'FLY10', 36.0, 1], [(float) $order->total_amount, (float) $order->voucher_discount, $order->voucher_code, (float) $esim->price, $esimCode->fresh()->used_count]);

        // Its one use is gone
        $buy('FLY10')->assertSessionHasErrors('promo');

        // And an eSIM code does nothing in the ordinary checkout
        $cart = \App\Models\Cart::create(['session_id' => 'x']);
        $this->assertFalse(app(\App\Services\DiscountService::class)->validateVoucher('FLY10', $cart, 500.0)['valid']);
    }

    public function test_the_teams_coverage_note_shows_on_the_destination_and_survives_a_refresh_of_the_plans(): void
    {
        $admin = User::factory()->create(['two_factor_enabled' => true]);
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin'])->id);
        $india = \App\Models\EsimLocation::where('code', 'IN')->sole();

        $this->actingAs($admin)->withSession(['2fa_passed' => true])->put(route('admin.esim.locations.note', $india), ['note' => 'Not guaranteed in Ladakh.'])->assertRedirect();
        auth()->logout();
        $this->get(route('esim.show', 'in'))->assertOk()->assertSee('data-esim-note', false)->assertSee('Not guaranteed in Ladakh.');
        $this->get(route('esim'))->assertSee('data-esim-phones', false);
    }

    public function test_the_country_list_starts_with_where_maldivians_travel_most_then_a_to_z(): void
    {
        foreach (['AL' => 'Albania', 'TH' => 'Thailand', 'SG' => 'Singapore', 'ZM' => 'Zambia'] as $code => $name) {
            (new \App\Models\EsimLocation)->forceFill(['code' => $code, 'name' => $name, 'type' => 1, 'available' => true])->save();
            $this->package('C'.$code, $code.'_1_7', $name.' 1GB', 10000, ['location_code' => $code]);
        }
        // India is featured (a card above), so it waits in the A to Z part
        $this->get(route('esim'))->assertOk()->assertViewHas('countries', fn ($list) => $list->pluck('code')->all() === ['TH', 'SG', 'AL', 'IN', 'ZM']);

        // Set in Admin: that order instead (still without the featured India); empty goes back to the usual list
        Setting::set(['esim_common' => 'ZM,IN,AL']);
        $this->get(route('esim'))->assertViewHas('countries', fn ($list) => $list->pluck('code')->all() === ['ZM', 'AL', 'IN', 'SG', 'TH']);
        Setting::set(['esim_common' => '']);
        $this->get(route('esim'))->assertViewHas('countries', fn ($list) => $list->pluck('code')->all() === ['TH', 'SG', 'AL', 'IN', 'ZM']);
    }

    public function test_an_esim_order_left_unpaid_at_the_banks_page_is_cancelled_after_an_hour(): void
    {
        $this->post(route('esim.buy', 'in'), ['package' => $this->plan->id, 'name' => 'Hawwa Ali', 'email' => 'hawwa@example.mv', 'phone' => '7771234', 'confirm_contact' => '1', 'agree' => '1'])->assertRedirect();
        $order = EsimOrder::sole()->order;

        $this->travel(30)->minutes();
        $this->artisan('orders:cancel-unpaid-card')->assertSuccessful();
        $this->assertSame('pending', $order->fresh()->status);

        $this->travel(40)->minutes();
        $this->artisan('orders:cancel-unpaid-card')->assertSuccessful();
        $this->assertSame(['cancelled', 'cancelled'], [$order->fresh()->status, EsimOrder::sole()->status]);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/esim/order')); // nothing was ever bought from eSIM Access
    }

    public function test_a_buyer_who_is_not_signed_in_must_tick_that_the_email_and_mobile_are_correct(): void
    {
        $this->get(route('esim.show', 'in'))->assertOk()->assertSee('name="confirm_contact"', false)
            ->assertSee('The link to your eSIM is sent to this email, and by SMS to a Maldivian number.');
        $this->post(route('esim.buy', 'in'), ['package' => $this->plan->id, 'name' => 'Hawwa Ali', 'email' => 'hawwa@example.mv', 'phone' => '7771234', 'agree' => '1'])->assertSessionHasErrors('confirm_contact');
        $this->assertSame(0, EsimOrder::count());

        // Signed in: the account's own details are used, and nothing is asked
        $customer = User::factory()->create(['email' => 'ali@example.mv']);
        $this->actingAs($customer)->get(route('esim.show', 'in'))->assertOk()->assertDontSee('name="confirm_contact"', false);
        $this->post(route('esim.buy', 'in'), ['package' => $this->plan->id, 'agree' => '1'])->assertRedirect('https://pay.bml.test/txn_test');
    }

    public function test_a_visitor_who_ticks_that_they_have_no_maldivian_number_buys_with_the_email_alone(): void
    {
        config(['sms.driver' => 'log']);
        app(\App\Services\Sms\SmsManager::class)->using(null);
        $buy = fn (array $more) => $this->post(route('esim.buy', 'in'), $more + ['package' => $this->plan->id, 'name' => 'John Smith', 'email' => 'john@example.com', 'confirm_contact' => '1', 'agree' => '1']);

        // Without the tick, a Maldivian number is needed: none, or a foreign one, is refused
        $buy([])->assertSessionHasErrors('phone');
        $buy(['phone' => '+44 7700 900123'])->assertSessionHasErrors('phone');
        $this->assertSame(0, EsimOrder::count());
        $this->get(route('esim.show', 'in'))->assertSee('name="no_mv_number"', false)->assertSee('data-esim-sms-line', false);

        // With it, the email is enough (a number typed anyway is left out)
        $buy(['no_mv_number' => '1', 'phone' => '+44 7700 900123'])->assertRedirect('https://pay.bml.test/txn_test');
        $esim = EsimOrder::sole();
        app(PaymentService::class)->confirm($esim->order);

        // The eSIM is issued, the account has the email only, and nothing is texted
        $account = User::where('email', 'john@example.com')->sole();
        $this->assertSame(['ready', $account->id, null, 'John Smith', null], [$esim->fresh()->status, $esim->fresh()->user_id, $account->phone, $account->name, $esim->order->fresh()->shipping_phone]);
        $this->assertSame(0, \App\Models\SmsMessage::where('type', 'esim_ready')->count());
        Notification::assertSentTo($account, EsimReady::class);
        $this->get($esim->order->fresh()->esimLink())->assertOk()->assertSee('data-esim-qr', false);
    }

    public function test_day_and_country_counts_are_in_dhivehi_on_the_esim_pages(): void
    {
        $dv = $this->withSession(['locale' => 'dv']);
        $dv->get(route('esim'))->assertOk()->assertSee('1 ޤައުމު')->assertDontSee('1 country');
        $dv->get(route('esim.show', 'in'))->assertOk()->assertSee('data-days-label="7 ދުވަސް"', false)->assertDontSee('7 days')
            // "1 GB" kept left-to-right inside Dhivehi text (it showed as "GB 1"), in the list and in the picker's buttons and summary
            ->assertSee('<bdi dir="ltr">1 GB</bdi>', false)->assertSee("if (name === 'vol') b.dir = 'ltr';", false)->assertSee("'\\u2066' + plan.volLabel + '\\u2069", false);

        // English is unchanged
        $this->withSession(['locale' => 'en'])->get(route('esim.show', 'in'))->assertSee('data-days-label="7 days"', false);
    }
}
