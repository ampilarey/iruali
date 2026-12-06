<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\OrderNotifier;
use App\Support\SmokeFetcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Support\FakeSmokeFetcher;
use Tests\TestCase;

class SmokeCommandTest extends TestCase
{
    use RefreshDatabase;

    private const HTML = '<!DOCTYPE html><html><form><input type="hidden" name="_token" value="t" autocomplete="off"></form> agree_terms</html>';

    private function fakeSite(): FakeSmokeFetcher
    {
        $site = (new FakeSmokeFetcher([], 'http://smoke.test'))
            ->on('GET /', 200, self::HTML)
            ->on('GET /sitemap.xml', 200, '<urlset><url><loc>http://smoke.test/products/p</loc></url><url><loc>http://smoke.test/categories/c</loc></url></urlset>')
            ->on('GET /robots.txt', 200, 'User-agent: *')
            ->on('GET /products/p', 200, self::HTML)
            ->on('GET /categories/c', 200, self::HTML)
            ->on('GET /search', 200, self::HTML)
            ->on('GET /cart', 200, self::HTML)
            ->on('GET /login', 200, self::HTML)
            ->on('GET /up', 200, 'ok')
            ->on('GET /api/health', 200, '{"status":"healthy","commit":"abc1234"}');
        $this->app->instance(SmokeFetcher::class, $site);

        return $site;
    }

    public function test_setup_creates_the_flagged_smoke_customer(): void
    {
        config(['services.smoke.email' => 'smoke@iruali.test', 'services.smoke.password' => 'smoke-pass-123']);

        $this->artisan('iruali:smoke --setup')->assertExitCode(0)->expectsOutputToContain('Smoke customer ready');

        $user = User::where('email', 'smoke@iruali.test')->firstOrFail();
        $this->assertTrue($user->is_smoke_test);
        $this->assertTrue($user->isSmokeTest());
        $this->assertTrue($user->is_active);
        $this->assertTrue($user->hasRole('customer'));
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('smoke-pass-123', $user->password));

        // Running it again only refreshes the password; no second account
        config(['services.smoke.password' => 'new-pass-456']);
        $this->artisan('iruali:smoke --setup')->assertExitCode(0);
        $this->assertSame(1, User::where('email', 'smoke@iruali.test')->count());
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('new-pass-456', $user->fresh()->password));
    }

    public function test_setup_refuses_without_credentials(): void
    {
        config(['services.smoke.email' => null, 'services.smoke.password' => null]);

        $this->artisan('iruali:smoke --setup')->assertExitCode(1);
        $this->assertSame(0, User::where('is_smoke_test', true)->count());
    }

    public function test_command_prints_a_table_and_exits_0_when_everything_passes(): void
    {
        $this->fakeSite();

        $this->artisan('iruali:smoke --base-url=http://smoke.test/')
            ->expectsOutputToContain('Smoke test against http://smoke.test')
            ->expectsOutputToContain('API health')
            ->expectsOutputToContain('SMOKE OK')
            ->assertExitCode(0);
    }

    public function test_command_exits_1_and_names_the_failing_check(): void
    {
        $this->fakeSite()->on('GET /api/health', 503, 'down');

        $this->artisan('iruali:smoke --base-url=http://smoke.test')
            ->expectsOutputToContain('HTTP 503')
            ->expectsOutputToContain('SMOKE FAILED (1 failures)')
            ->assertExitCode(1);
    }

    public function test_place_order_needs_the_smoke_user_and_picks_the_cheapest_product_in_stock(): void
    {
        $site = $this->fakeSite();
        config(['services.smoke.email' => 'smoke@iruali.test', 'services.smoke.password' => 'pw']);

        $this->artisan('iruali:smoke --base-url=http://smoke.test --place-order')
            ->expectsOutputToContain('run php artisan iruali:smoke --setup first')
            ->assertExitCode(1);

        $this->artisan('iruali:smoke --setup')->assertExitCode(0);
        $seller = User::factory()->create();
        Product::factory()->create(['seller_id' => $seller->id, 'price' => 5, 'stock_quantity' => 0, 'is_active' => true]);
        Product::factory()->create(['seller_id' => $seller->id, 'price' => 9, 'stock_quantity' => 3, 'is_active' => false]);
        $cheapest = Product::factory()->create(['seller_id' => $seller->id, 'price' => 12, 'stock_quantity' => 3, 'is_active' => true]);
        Product::factory()->create(['seller_id' => $seller->id, 'price' => 20, 'stock_quantity' => 3, 'is_active' => true]);

        // Card payments off (BML not set up): the round trip is skipped, not failed
        $this->artisan('iruali:smoke --base-url=http://smoke.test --place-order')
            ->expectsOutputToContain('Card payments are off: the order round trip is skipped.')
            ->expectsOutputToContain('SMOKE OK')
            ->assertExitCode(0);
        $this->assertNull($site->sent('POST', '/cart/add'));
        config(['services.bml.api_key' => 'test-key', 'services.bml.environment' => 'sandbox', 'services.bml.base_uri' => 'https://bml.test/public']);

        $site->on('POST /login', 302, '', ['Location' => 'http://smoke.test/'])
            ->on('POST /cart/add', 302, '', ['Location' => 'http://smoke.test/'])
            ->on('GET /checkout', 200, self::HTML)
            ->on('POST /orders', 302, '', ['Location' => 'https://pay.bml.test/t1'])
            ->on('GET https://pay.bml.test/t1', 200, 'BML')
            ->on('GET /orders', 200, '<a href="http://smoke.test/orders/7">o</a>')
            ->on('POST /orders/7/cancel', 302, '', ['Location' => 'http://smoke.test/orders/7'])
            ->on('GET /orders/7', 200, 'Cancelled');

        $this->artisan('iruali:smoke --base-url=http://smoke.test --place-order')
            ->expectsOutputToContain('Stock restored')
            ->expectsOutputToContain('SMOKE OK')
            ->assertExitCode(0);

        $this->assertSame($cheapest->id, $site->sent('POST', '/cart/add')['data']['product_id']);
        $this->assertSame('smoke@iruali.test', $site->sent('POST', '/login')['data']['email']);
    }

    public function test_a_shop_with_nothing_on_sale_skips_the_product_checks_instead_of_failing(): void
    {
        // A new site, or the test site after Admin → Sample data → Remove
        $this->fakeSite()->on('GET /sitemap.xml', 200, '<urlset><url><loc>http://smoke.test/categories/c</loc></url></urlset>');

        $this->artisan('iruali:smoke --base-url=http://smoke.test')
            ->expectsOutputToContain('no product on sale yet')
            ->expectsOutputToContain('SMOKE OK')
            ->assertExitCode(0);
    }

    public function test_a_sitemap_without_products_still_fails_while_products_are_on_sale(): void
    {
        Product::factory()->create(['is_active' => true, 'stock_quantity' => 3]);
        $this->fakeSite()->on('GET /sitemap.xml', 200, '<urlset><url><loc>http://smoke.test/categories/c</loc></url></urlset>');

        $this->artisan('iruali:smoke --base-url=http://smoke.test')
            ->expectsOutputToContain('sitemap lists no product, but products are on sale')
            ->expectsOutputToContain('SMOKE FAILED (1 failures)')
            ->assertExitCode(1);
    }

    public function test_place_order_with_nothing_in_stock_skips_the_order_round_trip(): void
    {
        $site = $this->fakeSite();
        config(['services.smoke.email' => 'smoke@iruali.test', 'services.smoke.password' => 'pw']);
        $this->artisan('iruali:smoke --setup')->assertExitCode(0);
        Product::factory()->create(['is_active' => true, 'stock_quantity' => 0]);

        $this->artisan('iruali:smoke --base-url=http://smoke.test --place-order')
            ->expectsOutputToContain('the order round trip is skipped')
            ->expectsOutputToContain('no product on sale with stock yet')
            ->expectsOutputToContain('SMOKE OK')
            ->assertExitCode(0);
        $this->assertNull($site->sent('POST', '/login'), 'no sign-in attempted');
    }

    public function test_smoke_customer_gets_no_emails_rewards_or_analytics(): void
    {
        Notification::fake();
        $smoke = User::factory()->create(['is_smoke_test' => true, 'loyalty_points' => 0]);
        $order = Order::factory()->create(['user_id' => $smoke->id, 'status' => 'pending', 'payment_status' => 'paid', 'loyalty_points_earned' => 50, 'total_amount' => 999]);

        app(OrderNotifier::class)->orderPlaced($order);
        Notification::assertNothingSentTo($smoke);

        app(\App\Services\OrderService::class)->awardRewards($order->fresh());
        $this->assertSame(0, $smoke->fresh()->loyalty_points);
        $this->assertNull($order->fresh()->loyalty_points_awarded_at);

        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin'])->id);
        $response = $this->actingAs($admin)->get('/admin/analytics')->assertOk();
        $this->assertSame(0, $response->viewData('stats')['total_orders']);
        $this->assertSame(0.0, $response->viewData('stats')['revenue']);
        $this->assertSame(1, $response->viewData('stats')['total_users'], 'the smoke customer is not counted, the admin is');
        $this->assertSame(0, Order::withoutSmokeTests()->count());
        $this->assertSame(1, Order::count());
    }

    /**
     * Card payment on, a product in stock, and the site answering as it does when BML will not create the
     * payment: the order is saved and its page offers "Pay now".
     */
    private function cardOrderLandingOnItsOwnPage(): FakeSmokeFetcher
    {
        $site = $this->fakeSite();
        config(['services.smoke.email' => 'smoke@iruali.test', 'services.smoke.password' => 'pw']);
        $this->artisan('iruali:smoke --setup')->assertExitCode(0);
        Product::factory()->create(['is_active' => true, 'price' => 12, 'stock_quantity' => 3]);
        config(['services.bml.api_key' => 'live-key', 'services.bml.environment' => 'production', 'services.bml.base_uri' => 'https://bml.test/public']);

        $site->on('POST /login', 302, '', ['Location' => 'http://smoke.test/'])
            ->on('POST /cart/add', 302, '', ['Location' => 'http://smoke.test/'])
            ->on('GET /checkout', 200, self::HTML)
            ->on('POST /orders', 302, '', ['Location' => 'http://smoke.test/orders/7'])
            ->on('GET /orders', 200, '<a href="http://smoke.test/orders/7">o</a>')
            ->on('POST /orders/7/cancel', 302, '', ['Location' => 'http://smoke.test/orders/7'])
            ->on('GET /orders/7', 200, '<form action="http://smoke.test/orders/7/pay"></form> Cancelled');

        return $site;
    }

    public function test_bml_refusing_the_key_does_not_fail_the_smoke_test_and_says_so_loudly(): void
    {
        $site = $this->cardOrderLandingOnItsOwnPage();
        \Illuminate\Support\Facades\Http::fake(['bml.test/*' => \Illuminate\Support\Facades\Http::response(['message' => 'Unauthorized'], 401)]);

        $this->artisan('iruali:smoke --base-url=http://smoke.test --place-order')
            ->expectsOutputToContain('BML refused the API key (HTTP 401/403)') // the table row
            ->expectsOutputToContain('WARNING: BML refused the API key. The code is fine, but customers cannot pay by card.')
            ->expectsOutputToContain('SMOKE OK')
            ->assertExitCode(0);

        // The smoke order was still cancelled, and its stock is as it was
        $this->assertNotNull($site->sent('POST', '/orders/7/cancel'));
        $this->assertSame(3, (int) Product::sole()->stock_quantity);
    }

    public function test_bml_down_or_answering_500_is_still_a_failure(): void
    {
        $this->cardOrderLandingOnItsOwnPage();
        $status = 500;
        \Illuminate\Support\Facades\Http::fake(['bml.test/*' => function () use (&$status) {
            return \Illuminate\Support\Facades\Http::response(['message' => 'x'], $status);
        }]);

        foreach ([500, 404] as $status) { // 404: BML accepts the key, so the payment failed for another reason

            $this->artisan('iruali:smoke --base-url=http://smoke.test --place-order')
                ->expectsOutputToContain('BML did not answer; the order page offers "Pay now" instead')
                ->doesntExpectOutputToContain('WARNING: BML refused the API key')
                ->expectsOutputToContain('SMOKE FAILED (1 failures)')
                ->assertExitCode(1);
        }
    }

    public function test_the_sitemap_is_built_afresh_when_a_product_goes_on_show_and_before_the_smoke_test(): void
    {
        // Built while nothing was on sale, then the first product is approved: the next sitemap lists it
        $product = Product::factory()->create(['is_active' => false, 'slug' => 'borges-vinegar']);
        $this->assertStringNotContainsString('/products/borges-vinegar', $this->get('/sitemap.xml')->getContent());
        $product->update(['is_active' => true]);
        $this->assertStringContainsString('/products/borges-vinegar', $this->get('/sitemap.xml')->getContent());
        $product->update(['is_active' => false]);
        $this->assertStringNotContainsString('/products/borges-vinegar', $this->get('/sitemap.xml')->getContent());

        // A sitemap kept from before (whatever changed it) never fails a deploy: the smoke test drops it first
        \Illuminate\Support\Facades\Cache::put('sitemap.xml', 'stale', 3600);
        $this->fakeSite();
        $this->artisan('iruali:smoke --base-url=http://smoke.test')->assertExitCode(0);
        $this->assertFalse(\Illuminate\Support\Facades\Cache::has('sitemap.xml'));
    }
}
