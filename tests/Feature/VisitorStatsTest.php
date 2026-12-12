<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\PageView;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\VisitorStats;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * iruali's own visitor statistics (Admin → Analytics → Visitors): storefront pages people see, where they
 * came from and their device; never robots, link previews, staff, admin or Seller Centre pages.
 */
class VisitorStatsTest extends TestCase
{
    use RefreshDatabase;

    protected const PHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1';

    protected const COMPUTER = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

    protected function staff(string $role = 'admin'): User
    {
        $user = User::factory()->create(['two_factor_enabled' => true]);
        $user->roles()->attach(Role::firstOrCreate(['name' => $role], ['display_name' => ucfirst($role)])->id);

        return $user;
    }

    protected function visit(string $url, string $agent = self::PHONE, array $headers = []): void
    {
        $this->withHeaders(['User-Agent' => $agent] + $headers)->get($url);
    }

    public function test_people_seeing_storefront_pages_are_counted_with_where_they_came_from_and_their_device(): void
    {
        $category = Category::factory()->create(['status' => 'active']);
        $product = Product::factory()->create(['category_id' => $category->id, 'is_active' => true, 'approved_at' => now(), 'stock_quantity' => 3, 'name' => ['en' => 'Reef Tee']]);

        $this->visit('/', self::PHONE, ['Referer' => 'https://www.google.com/']);
        $this->visit('/products/'.$product->slug, self::PHONE, ['Referer' => url('/')]); // within iruali: no source
        $this->visit('/products/'.$product->slug.'?utm_source=whatsapp', self::COMPUTER);
        $this->visit('/', self::COMPUTER); // the same visitor again with no address it came from: no second source

        $views = PageView::orderBy('id')->get();
        $this->assertSame(['/', '/products/'.$product->slug, '/products/'.$product->slug, '/'], $views->pluck('path')->all());
        $this->assertSame(['google', null, 'whatsapp', null], $views->pluck('source')->all());
        $this->assertSame(['phone', 'phone', 'computer', 'computer'], $views->pluck('device')->all());
        $this->assertSame([null, $product->id, $product->id, null], $views->pluck('product_id')->all());
        $this->assertSame(64, strlen($views[0]->session_hash), 'a hash, never the session id itself');
        $this->assertNotSame(session()->getId(), $views[0]->session_hash);

        // On the admin page
        $page = $this->actingAs($this->staff())->get('/admin/analytics?visitors=7')->assertOk()
            ->assertSee('data-visitors', false)->assertSee('Reef Tee')->assertSee('Google')->assertSee('WhatsApp')->assertSee('Home page');
        $this->assertMatchesRegularExpression('/data-visitor-stat="pages-seen">4</', $page->getContent());
        $this->get('/admin/analytics?visitors=1')->assertOk()->assertSee('aria-current="page" >Today', false);
    }

    public function test_robots_previews_prefetches_and_errors_are_not_counted_and_the_team_is_never_a_visitor(): void
    {
        $this->visit('/', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)');
        $this->visit('/', 'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)');
        $this->visit('/', 'WhatsApp/2.23.20.0');
        $this->visit('/', 'curl/8.5.0');
        $this->visit('/', '');
        $this->visit('/', self::PHONE, ['Sec-Purpose' => 'prefetch']);
        $this->visit('/', self::PHONE, ['Sec-Fetch-Dest' => 'empty', 'Sec-Fetch-Mode' => 'cors']); // the service worker keeping an offline copy
        $this->visit('/offline', self::PHONE);
        $this->visit('/no-such-page-here', self::PHONE);
        $this->withHeaders(['User-Agent' => self::PHONE])->getJson('/');
        $admin = $this->staff();
        $this->actingAs($admin)->withHeaders(['User-Agent' => self::PHONE])->get('/');
        $this->actingAs($admin)->withHeaders(['User-Agent' => self::PHONE])->get('/admin/analytics');

        // The team's own pages are kept apart (who: staff) and are never visitors
        $this->assertSame(0, PageView::where('who', '!=', 'staff')->count());
        $this->assertSame(0, VisitorStats::report(7)['views']);
    }

    public function test_sources_devices_and_pruning(): void
    {
        $source = function (?string $referrer, string $query = '') {
            $request = \Illuminate\Http\Request::create('https://iruali.test/'.$query, 'GET', [], [], [], $referrer ? ['HTTP_REFERER' => $referrer] : []);

            return VisitorStats::source($request);
        };
        config(['app.url' => 'https://iruali.test']);
        $this->assertSame(['direct', null], $source(null));
        $this->assertSame(['google', null], $source('https://www.google.com.mv/'));
        $this->assertSame(['facebook', null], $source('https://l.facebook.com/l.php?u=x'));
        $this->assertSame(['instagram', null], $source('https://l.instagram.com/'));
        $this->assertSame(['x', null], $source('https://t.co/abc'));
        $this->assertSame(['other', 'sun.mv'], $source('https://sun.mv/news/1'));
        $this->assertSame([null, null], $source('https://iruali.test/deals'));
        $this->assertSame(['facebook', null], $source(null, '?utm_source=fb'));
        $this->assertSame(['other', 'newsletter'], $source(null, '?utm_source=newsletter'));

        $this->assertSame('tablet', VisitorStats::device('Mozilla/5.0 (iPad; CPU OS 17_0 like Mac OS X)'));
        $this->assertSame('tablet', VisitorStats::device('Mozilla/5.0 (Linux; Android 14; SM-X700) Safari/537.36'));
        $this->assertSame('phone', VisitorStats::device('Mozilla/5.0 (Linux; Android 14; Pixel 8) Mobile Safari/537.36'));
        $this->assertSame('computer', VisitorStats::device(self::COMPUTER));

        PageView::create(['day' => now()->subDays(91)->toDateString(), 'session_hash' => str_repeat('a', 64), 'path' => '/', 'device' => 'phone', 'source' => 'direct']);
        PageView::create(['day' => now()->subDays(5)->toDateString(), 'session_hash' => str_repeat('b', 64), 'path' => '/', 'device' => 'phone', 'source' => 'direct']);
        $this->assertSame(1, VisitorStats::prune());
        $this->assertSame(1, PageView::count());

        $report = VisitorStats::report(7);
        $this->assertSame([1, 1, 7], [$report['visitors'], $report['views'], $report['daily']->count()]);
        $this->assertSame(0, VisitorStats::report(1)['visitors']);
    }

    public function test_the_seller_centre_and_admin_are_counted_apart_and_never_as_visitors(): void
    {
        $shop = User::factory()->create(['is_seller' => true, 'seller_approved' => true, 'business_name' => 'Coral Corner']);
        $shop->roles()->attach(Role::firstOrCreate(['name' => 'seller'], ['display_name' => 'Seller'])->id);
        $customer = User::factory()->create();
        $admin = $this->staff();

        $this->visit('/'); // a guest
        $this->actingAs($customer)->withHeaders(['User-Agent' => self::PHONE])->get('/');
        $this->actingAs($customer)->withHeaders(['User-Agent' => self::PHONE])->get('/deals');
        $this->actingAs($shop)->withHeaders(['User-Agent' => self::PHONE])->get('/');
        $this->actingAs($shop)->withHeaders(['User-Agent' => self::PHONE])->get('/seller/dashboard')->assertOk();
        $this->actingAs($shop)->withHeaders(['User-Agent' => self::PHONE])->get('/seller/orders')->assertOk();
        $this->actingAs($admin)->withHeaders(['User-Agent' => self::COMPUTER])->get('/')->assertOk();
        $this->actingAs($admin)->withHeaders(['User-Agent' => self::COMPUTER])->get('/admin/orders')->assertOk();

        $this->assertSame(['shop' => 5, 'seller' => 2, 'admin' => 1], PageView::query()->selectRaw('area, COUNT(*) as n')->groupBy('area')->pluck('n', 'area')->map(fn ($n) => (int) $n)->sortKeysUsing(fn ($a, $b) => array_search($a, ['shop', 'seller', 'admin']) <=> array_search($b, ['shop', 'seller', 'admin']))->all());
        $this->assertSame(['customer', 'guest', 'seller', 'staff'], PageView::query()->distinct()->orderBy('who')->pluck('who')->all());
        $this->assertNull(PageView::where('who', 'guest')->value('account_hash'));
        $this->assertSame(VisitorStats::accountHash($customer->id), PageView::where('who', 'customer')->value('account_hash'));

        $report = VisitorStats::report(7);
        // The shop's pages seen: the guest's, the customer's two and the shop's one; not the team's, not the Seller Centre
        $this->assertSame(4, $report['views']);
        $this->assertSame(2, $report['signed_in'], 'the customer and the shop, each once however many pages');
        $this->assertSame(1, $report['people']['customer']);
        $this->assertSame(1, $report['people']['seller']);
        $this->assertSame(['people' => 1, 'visits' => 1, 'views' => 2], $report['areas']['seller']);
        $this->assertSame(['people' => 1, 'visits' => 1, 'views' => 1], $report['areas']['admin']);
        $this->assertSame(1, $report['areas']['staff_shop']);

        $page = $this->actingAs($admin)->get('/admin/analytics?visitors=7')->assertOk()->assertSee('data-visitor-who', false)->assertSee('data-visitor-areas', false)->assertSee('Seller Centre');
        $this->assertMatchesRegularExpression('/data-visitor-signed-in>2</', $page->getContent());
    }

    public function test_visitors_are_counted_by_the_island_they_shop_for(): void
    {
        $male = \App\Models\Island::create(['name' => ['en' => 'Malé'], 'atoll' => 'Kaafu', 'is_active' => true]);
        $addu = \App\Models\Island::create(['name' => ['en' => 'Hithadhoo'], 'atoll' => 'Seenu', 'is_active' => true]);

        $this->visit('/'); // nothing chosen
        $this->withSession([\App\Services\ShoppingIsland::SESSION_ISLAND => $male->id])->withHeaders(['User-Agent' => self::PHONE])->get('/');
        $this->withSession([\App\Services\ShoppingIsland::SESSION_ISLAND => $male->id])->withHeaders(['User-Agent' => self::PHONE])->get('/deals');
        $this->withSession([\App\Services\ShoppingIsland::SESSION_ISLAND => $addu->id])->withHeaders(['User-Agent' => self::PHONE])->get('/');

        $this->assertSame([null, $male->id, $male->id, $addu->id], PageView::orderBy('id')->pluck('island_id')->all());
        $report = VisitorStats::report(7);
        $this->assertContains('Malé', $report['islands']->pluck('island')->all());
        $this->assertSame(['Kaafu', 'Seenu'], $report['atolls']->pluck('atoll')->sort()->values()->all());
        $this->actingAs($this->staff())->get('/admin/analytics?visitors=7')->assertOk()->assertSee('data-visitor-islands', false)->assertSee('Malé')->assertSee('Seenu')->assertSee('No island chosen');
    }

    /** Every page after a visitor's first comes through the site's service worker: a navigation it fetched for them. */
    public function test_pages_the_service_worker_fetches_for_a_visitor_are_counted(): void
    {
        $this->visit('/', self::PHONE, ['Sec-Fetch-Dest' => 'document', 'Sec-Fetch-Mode' => 'navigate']);
        $this->visit('/deals', self::PHONE, ['Sec-Fetch-Dest' => 'empty', 'Sec-Fetch-Mode' => 'navigate']);
        $this->visit('/', self::PHONE, ['Sec-Fetch-Dest' => 'empty', 'Sec-Fetch-Mode' => 'navigate']);

        $this->assertSame(['/', '/deals', '/'], PageView::orderBy('id')->pluck('path')->all());
    }

    public function test_orders_are_counted_by_where_the_visitor_came_from_and_their_island(): void
    {
        $male = \App\Models\Island::create(['name' => ['en' => 'Malé'], 'atoll' => 'Kaafu', 'is_active' => true]);
        $customer = User::factory()->create();
        $order = \App\Models\Order::factory()->create(['user_id' => $customer->id, 'total_amount' => 250]);

        // Arrived from Instagram as a guest, chose an island, signed in (a new session id) and ordered
        $this->visit('/?utm_source=instagram');
        $this->assertSame('instagram', session(VisitorStats::SESSION_SOURCE));
        $this->visit('/deals', self::PHONE, ['Referer' => 'https://www.google.com/']);
        $this->assertSame('instagram', session(VisitorStats::SESSION_SOURCE), 'the first arrival stays');

        $request = \Illuminate\Http\Request::create('/orders', 'POST', server: ['HTTP_USER_AGENT' => self::PHONE]);
        $request->setLaravelSession(app('session.store'));
        $request->session()->put(VisitorStats::SESSION_SOURCE, 'instagram');
        $request->session()->put(\App\Services\ShoppingIsland::SESSION_ISLAND, $male->id);
        $this->actingAs($customer);
        app()->instance('request', $request); // the request's user is then the signed-in customer
        VisitorStats::recordOrder($order, $request);
        VisitorStats::recordOrder($order, $request); // once per order

        $row = \App\Models\VisitorOrder::sole();
        $this->assertSame(['instagram', $male->id, 'customer', '250.00'], [$row->source, (int) $row->island_id, $row->who, (string) $row->total]);

        $report = VisitorStats::report(7);
        $this->assertSame(1, $report['placed']);
        $instagram = $report['by_source']->firstWhere('source', 'instagram');
        $this->assertSame([1, 1, 100.0, 250.0], [$instagram->visitors, $instagram->orders, $instagram->rate, $instagram->revenue]);
        $this->assertSame('Malé', $report['island_orders']->first()->island);
        $this->assertSame(1, $report['island_orders']->first()->orders);

        // The team's own orders and robots are not counted
        $staffRequest = \Illuminate\Http\Request::create('/orders', 'POST', server: ['HTTP_USER_AGENT' => self::PHONE]);
        $staff = $this->staff();
        $staffRequest->setUserResolver(fn () => $staff);
        VisitorStats::recordOrder(\App\Models\Order::factory()->create(), $staffRequest);
        $this->assertSame(1, \App\Models\VisitorOrder::count());

        $this->actingAs($this->staff())->get('/admin/analytics?visitors=7')->assertOk()->assertSee('data-visitor-orders', false)->assertSee('data-visitor-order-source="instagram"', false)->assertSee('Orders placed');
    }

    public function test_searches_are_kept_with_what_they_found_and_the_busiest_hour_is_shown(): void
    {
        $category = Category::factory()->create(['status' => 'active']);
        Product::factory()->create(['category_id' => $category->id, 'is_active' => true, 'approved_at' => now(), 'stock_quantity' => 3, 'name' => ['en' => 'Reef Tee']]);

        $this->visit('/search?q=Reef');
        $this->visit('/search?q=reef&page=2'); // the same search, its next page
        $this->visit('/search?q=%20Snow%20%20Shovel%20');
        $this->visit('/search?q=snow+shovel');
        $this->visit('/search?q=reef', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)');

        $this->assertSame(['reef', 'snow shovel', 'snow shovel'], \App\Models\SiteSearch::orderBy('id')->pluck('term')->all());
        $this->assertSame(0, (int) \App\Models\SiteSearch::where('term', 'snow shovel')->value('results'));
        $this->assertGreaterThan(0, (int) \App\Models\SiteSearch::where('term', 'reef')->value('results'));

        $report = VisitorStats::report(7);
        $this->assertSame(['snow shovel'], $report['not_found']->pluck('term')->all());
        $this->assertSame(2, (int) $report['not_found']->first()->times);
        $this->assertSame(now()->hour, $report['hours']->sortDesc()->keys()->first());
        $this->assertCount(24, $report['hours']);

        $this->actingAs($this->staff())->get('/admin/analytics?visitors=7')->assertOk()->assertSee('data-visitor-searches', false)->assertSee('snow shovel')->assertSee('data-visitor-busiest', false);

        // Old rows go with the page views
        \App\Models\SiteSearch::query()->update(['day' => now()->subDays(VisitorStats::RETENTION_DAYS + 1)->toDateString()]);
        VisitorStats::prune();
        $this->assertSame(0, \App\Models\SiteSearch::count());
    }
}
