<?php

namespace Tests\Feature;

use App\Models\EsimLocation;
use App\Models\EsimPackage;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\Esim\EsimAccessClient;
use App\Services\Esim\EsimAccessException;
use App\Services\Esim\EsimCatalogue;
use App\Services\Esim\EsimPricing;
use App\Support\OwnShop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Travel eSIMs, step 1 (docs/ESIM_PLAN.md): the eSIM Access connection, the plan list kept in the
 * database, the selling price worked out from cost, exchange rate and margin, and Admin → eSIM.
 */
class EsimCatalogueTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array<string, mixed>> the plans eSIM Access "offers" */
    protected array $plans = [];

    protected bool $accept = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->plans = [
            ['packageCode' => 'IN1', 'slug' => 'IN_1_7', 'name' => 'India 1GB 7Days', 'price' => 20000, 'currencyCode' => 'USD', 'volume' => 1073741824, 'smsStatus' => 0, 'dataType' => 1, 'unusedValidTime' => 180, 'duration' => 7, 'durationUnit' => 'DAY', 'location' => 'IN', 'locationCode' => 'IN', 'activeType' => 2, 'retailPrice' => 40000, 'speed' => '4G/5G', 'ipExport' => 'HK', 'supportTopUpType' => 2, 'fupPolicy' => '', 'locationNetworkList' => [['locationName' => 'India', 'operatorList' => [['operatorName' => 'Airtel', 'networkType' => '5G']]]]],
            ['packageCode' => 'IND', 'slug' => 'IN_1_Daily', 'name' => 'India 1GB/Day', 'price' => 10000, 'currencyCode' => 'USD', 'volume' => 1073741824, 'dataType' => 2, 'duration' => 1, 'durationUnit' => 'DAY', 'location' => 'IN', 'locationCode' => 'IN', 'activeType' => 2, 'supportTopUpType' => 3, 'fupPolicy' => '384 Kbps'],
            ['packageCode' => 'NA1', 'slug' => 'NA-3_1_7', 'name' => 'North America 1GB 7Days', 'price' => 57000, 'currencyCode' => 'USD', 'volume' => 1073741824, 'dataType' => 1, 'duration' => 7, 'durationUnit' => 'DAY', 'location' => 'MX,US,CA', 'activeType' => 2],
        ];
        Http::fake(function ($request) {
            if (! $this->accept) {
                return Http::response(['success' => false, 'errorCode' => '101003', 'errorMsg' => 'Request signature mismatch.', 'obj' => null]);
            }

            return match (true) {
                str_contains($request->url(), '/balance/query') => Http::response(['success' => true, 'errorCode' => '0', 'obj' => ['balance' => 940000]]),
                str_contains($request->url(), '/location/list') => Http::response(['success' => true, 'obj' => ['locationList' => [
                    ['code' => 'IN', 'name' => 'India', 'type' => 1, 'subLocationList' => null],
                    ['code' => 'NA-3', 'name' => 'North America', 'type' => 2, 'subLocationList' => [['code' => 'US', 'name' => 'United States'], ['code' => 'CA', 'name' => 'Canada'], ['code' => 'MX', 'name' => 'Mexico']]],
                ]]]),
                str_contains($request->url(), '/package/list') => Http::response(['success' => true, 'obj' => ['packageList' => $this->plans]]),
                default => Http::response(['success' => false, 'errorCode' => '000001', 'errorMsg' => 'Server error']),
            };
        });
    }

    protected function admin(): User
    {
        $admin = User::factory()->create(['two_factor_enabled' => true]);
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin'])->id);

        return $admin;
    }

    protected function keys(): void
    {
        Setting::set(['esim_access_code' => Crypt::encryptString('ACCESS-CODE-1'), 'esim_secret_key' => Crypt::encryptString('SECRET-KEY-1')]);
    }

    public function test_requests_carry_the_access_code_and_a_signature_made_with_the_secret_key(): void
    {
        $this->keys();
        $this->assertSame(94.0, app(EsimAccessClient::class)->balance());
        app(EsimAccessClient::class)->packages(['locationCode' => 'IN']);

        Http::assertSent(function ($request) {
            if (! str_contains($request->url(), 'https://api.esimaccess.com/api/v1/open/package/list')) {
                return false;
            }
            $expected = hash_hmac('sha256', $request->header('RT-Timestamp')[0].$request->header('RT-RequestID')[0].'ACCESS-CODE-1'.$request->body(), 'SECRET-KEY-1');

            return $request->method() === 'POST' && $request->header('RT-AccessCode')[0] === 'ACCESS-CODE-1'
                && $request->header('RT-Signature')[0] === $expected && $request->body() === '{"locationCode":"IN","type":"BASE"}'
                && strlen($request->header('RT-Timestamp')[0]) === 13;
        });

        // An error from eSIM Access carries its code
        $this->accept = false;
        try {
            app(EsimAccessClient::class)->balance();
            $this->fail('expected an exception');
        } catch (EsimAccessException $e) {
            $this->assertSame('101003', $e->errorCode);
            $this->assertSame('Request signature mismatch.', $e->getMessage());
        }
    }

    public function test_an_admin_saves_the_keys_only_when_esim_access_accepts_them_and_they_are_never_shown(): void
    {
        $this->actingAs($this->admin())->withSession(['2fa_passed' => true]);
        $this->get(route('admin.esim'))->assertOk()->assertSee('Not set up')->assertSee('Save the eSIM Access keys first.');

        $this->accept = false;
        $this->put(route('admin.esim.keys'), ['access_code' => 'ACCESS-CODE-1', 'secret_key' => 'WRONG-KEY-1'])->assertSessionHasErrors('access_code');
        $this->assertFalse(EsimAccessClient::configured());

        $this->accept = true;
        $this->put(route('admin.esim.keys'), ['access_code' => 'ACCESS-CODE-1', 'secret_key' => 'SECRET-KEY-1'])->assertRedirect(route('admin.esim'))->assertSessionHas('success');
        $this->assertSame('ACCESS-CODE-1', EsimAccessClient::accessCode());
        $this->assertSame('SECRET-KEY-1', EsimAccessClient::secretKey());
        $this->assertStringNotContainsString('ACCESS-CODE-1', (string) Setting::get('esim_access_code'));
        $this->get(route('admin.esim'))->assertOk()->assertSee('Keys set')->assertSee('USD 94.00')->assertDontSee('ACCESS-CODE-1')->assertDontSee('SECRET-KEY-1');
        $this->assertStringNotContainsString('SECRET-KEY-1', (string) json_encode(\Illuminate\Support\Facades\DB::table('audit_logs')->get()));

        // Only admins: a manager or support cannot open it
        foreach (['manager', 'support'] as $role) {
            $staff = User::factory()->create(['two_factor_enabled' => true]);
            $staff->roles()->attach(Role::firstOrCreate(['name' => $role], ['display_name' => ucfirst($role)])->id);
            $this->actingAs($staff)->withSession(['2fa_passed' => true])->get(route('admin.esim'))->assertForbidden();
        }
    }

    public function test_the_plan_list_is_copied_in_and_plans_no_longer_offered_are_kept_but_unavailable(): void
    {
        $this->keys();
        $this->assertSame(['packages' => 3, 'locations' => 2], app(EsimCatalogue::class)->sync());

        $india = EsimPackage::where('package_code', 'IN1')->sole();
        $this->assertSame(['IN_1_7', 'IN', 20000, 1073741824, 7, 1, 2, 2, '4G/5G'], [$india->slug, $india->location_code, $india->price, $india->volume, $india->duration, $india->data_type, $india->active_type, $india->support_topup_type, $india->speed]);
        $this->assertSame('Airtel', $india->networks[0]['operators'][0]['name']);
        $this->assertTrue($india->canTopUp());
        $this->assertSame('1 GB', $india->dataLabel());
        $this->assertTrue(EsimPackage::where('package_code', 'IND')->sole()->isDaily());
        // A regional plan without its own code takes it from the slug
        $this->assertSame('NA-3', EsimPackage::where('package_code', 'NA1')->sole()->location_code);
        $this->assertSame(3, count(EsimLocation::where('code', 'NA-3')->sole()->countries));

        // The admin switched a plan off; a later sync changes its price and leaves the switch alone
        $india->forceFill(['enabled' => false])->save();
        $this->plans[0]['price'] = 25000;
        unset($this->plans[2]);
        $this->plans = array_values($this->plans);
        app(EsimCatalogue::class)->sync();
        $this->assertSame([25000, false, true], [$india->fresh()->price, $india->fresh()->enabled, $india->fresh()->available]);
        $this->assertFalse(EsimPackage::where('package_code', 'NA1')->sole()->available);
        $this->assertSame(1, EsimPackage::sellable()->count());

        // An empty answer is a fault: nothing is wiped
        $this->plans = [];
        try {
            app(EsimCatalogue::class)->sync();
            $this->fail('expected an exception');
        } catch (EsimAccessException) {
            $this->assertSame(2, EsimPackage::where('available', true)->count());
        }
        $this->artisan('esim:sync')->assertFailed();
    }

    public function test_the_selling_price_is_cost_at_the_exchange_rate_plus_the_margin_rounded_up(): void
    {
        $this->keys();
        app(EsimCatalogue::class)->sync();
        $india = EsimPackage::where('package_code', 'IN1')->sole(); // USD 2.00
        $daily = EsimPackage::where('package_code', 'IND')->sole(); // USD 1.00 a day
        $region = EsimPackage::where('package_code', 'NA1')->sole(); // USD 5.70
        $pricing = app(EsimPricing::class);

        Setting::set(['esim_usd_rate' => 16, 'esim_margin_percent' => 25, 'esim_round_to' => 1, 'esim_margins' => "IN 50\nna-3: 10%"]);
        // USD 2.00 × 16 = MVR 32 cost; +50% for India = MVR 48
        $this->assertSame([32.0, 48.0, 16.0], [$pricing->cost($india), $pricing->price($india), $pricing->profit($india)]);
        // A daily plan for 5 days: USD 5.00 × 16 = MVR 80; +50% = MVR 120
        $this->assertSame([80.0, 120.0], [$pricing->cost($daily, 5), $pricing->price($daily, 5)]);
        // USD 5.70 × 16 = MVR 91.20; +10% = MVR 100.32, rounded up to MVR 101
        $this->assertSame(101.0, $pricing->price($region));

        // No margin for a destination: the general one; rounding to MVR 5
        Setting::set(['esim_margins' => '', 'esim_round_to' => 5]);
        $this->assertSame(40.0, $pricing->price($india)); // 32 × 1.25 = 40 exactly
        $this->assertSame(115.0, $pricing->price($region)); // 91.20 × 1.25 = 114 → 115
    }

    public function test_an_admin_sets_prices_refreshes_plans_and_can_only_switch_selling_on_when_everything_is_ready(): void
    {
        $this->actingAs($this->admin())->withSession(['2fa_passed' => true]);
        $settings = ['esim_usd_rate' => 15.5, 'esim_margin_percent' => 20, 'esim_round_to' => 1, 'esim_margins' => 'IN 30', 'esim_featured' => 'sa, in'];

        // No keys, no own shop: selling cannot be switched on
        $this->put(route('admin.esim.settings'), $settings + ['esim_enabled' => 1])->assertSessionHasErrors('esim_enabled');
        $this->put(route('admin.esim.settings'), ['esim_margins' => 'thirty percent for India'] + $settings)->assertSessionHasErrors('esim_margins');
        $this->put(route('admin.esim.settings'), $settings)->assertSessionHasNoErrors();
        $this->assertSame([15.5, 30.0, 20.0, ['SA', 'IN']], [EsimPricing::usdRate(), EsimPricing::marginPercent('IN'), EsimPricing::marginPercent('LK'), EsimCatalogue::featured()]);
        // "Countries listed first": empty is the usual list, a value is cleaned up like the featured ones, a bad one refused
        $this->assertSame(config('esim.common'), EsimCatalogue::common());
        $this->put(route('admin.esim.settings'), $settings + ['esim_common' => 'Thailand and Sri Lanka'])->assertSessionHasErrors(['esim_common' => 'Write country codes separated by commas, like "LK, TH, SG, AE".']);
        $this->put(route('admin.esim.settings'), $settings + ['esim_common' => ' th, lk ,sg'])->assertSessionHasNoErrors();
        $this->assertSame(['TH', 'LK', 'SG'], EsimCatalogue::common());
        $this->get(route('admin.esim'))->assertOk()->assertSee('Countries listed first')->assertSee('>TH, LK, SG</textarea>', false);

        $this->keys();
        $this->post(route('admin.esim.sync'))->assertRedirect(route('admin.esim'))->assertSessionHas('success');
        // The message is shown once (the page header shows it; the page must not repeat it)
        $this->assertSame(1, substr_count($this->followingRedirects()->post(route('admin.esim.sync'))->getContent(), '3 plans in 2 destinations.'));
        // USD 2.00 × 15.5 = MVR 31.00; +30% = MVR 40.30 → MVR 41
        $this->get(route('admin.esim', ['destination' => 'IN']))->assertOk()->assertSee('India 1GB 7Days')->assertSee('USD 2.00')->assertSee('MVR 31.00')->assertSee('MVR 41.00')->assertSee('MVR 10.00');

        $package = EsimPackage::where('package_code', 'IN1')->sole();
        $this->put(route('admin.esim.packages.toggle', $package), ['enabled' => 0])->assertRedirect();
        $this->assertFalse($package->fresh()->enabled);

        // With the keys and iruali's own shop chosen, selling can be switched on
        $shop = User::factory()->create(['is_seller' => true, 'seller_approved' => true, 'business_name' => 'iruali Direct']);
        Setting::set(['own_shop_id' => $shop->id]);
        OwnShop::flush();
        $this->put(route('admin.esim.settings'), $settings + ['esim_enabled' => 1])->assertSessionHasNoErrors();
        $this->assertTrue((bool) Setting::get('esim_enabled'));
        // Removing the keys switches it off again
        $this->delete(route('admin.esim.keys.remove'))->assertRedirect();
        $this->assertFalse((bool) Setting::get('esim_enabled'));
        $this->assertFalse(EsimAccessClient::configured());
    }
}
