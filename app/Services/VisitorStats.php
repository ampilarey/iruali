<?php

namespace App\Services;

use App\Models\Order;
use App\Models\PageView;
use App\Models\Product;
use App\Models\SiteSearch;
use App\Models\VisitorOrder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * iruali's own visitor statistics (Admin → Analytics → Visitors): pages seen on the storefront, where
 * visitors came from and on what kind of device. Like the shopping funnel (FunnelService) it uses no
 * cookie of its own and keeps nothing that names a person: the visitor is a hash of the session that
 * changes every day, the source is one word, and rows go after 90 days. Robots, link previews, staff
 * and the site's own checks are left out. Recording never breaks the page.
 */
class VisitorStats
{
    public const RETENTION_DAYS = 90;

    /** Where a visitor came from, by the address of the page that sent them (or ?utm_source=) */
    public const SOURCES = [
        'google' => ['google.'],
        'facebook' => ['facebook.com', 'fb.com', 'fb.me', 'messenger.com'],
        'instagram' => ['instagram.com'],
        'whatsapp' => ['whatsapp.com', 'wa.me'],
        'tiktok' => ['tiktok.com'],
        'telegram' => ['t.me', 'telegram.org', 'telegram.me'],
        'youtube' => ['youtube.com', 'youtu.be'],
        'x' => ['t.co', 'x.com', 'twitter.com'],
        'viber' => ['viber.com'],
        'search' => ['bing.com', 'duckduckgo.com', 'yahoo.', 'ecosia.org', 'yandex.', 'baidu.com'],
    ];

    /** How each source is named on the admin page */
    public const SOURCE_NAMES = [
        'direct' => 'Typed the address, a bookmark or an app', 'google' => 'Google', 'facebook' => 'Facebook',
        'instagram' => 'Instagram', 'whatsapp' => 'WhatsApp', 'tiktok' => 'TikTok', 'telegram' => 'Telegram',
        'youtube' => 'YouTube', 'x' => 'X (Twitter)', 'viber' => 'Viber', 'search' => 'Other search engines', 'other' => 'Other websites',
    ];

    public const DEVICES = ['phone' => 'Phone', 'tablet' => 'Tablet', 'computer' => 'Computer'];

    /** Robots, link previews, monitors and scripts: not visitors */
    protected const ROBOTS = '/bot|crawl|spider|slurp|facebookexternalhit|facebookcatalog|meta-externalagent|whatsapp|telegram|viber|skype|discord|slack|preview|embedly|headless|lighthouse|pagespeed|gtmetrix|pingdom|uptime|monitor|curl|wget|python|php|java\/|go-http|okhttp|axios|node-fetch|libwww|httpclient|scrapy|semrush|ahrefs|mj12|dotbot|petal|bytespider|gptbot|claude|perplexity|ccbot|applebot/i';

    /**
     * Count this request if it is a person seeing a storefront page.
     */
    public static function record(Request $request, Response $response): void
    {
        try {
            if (! self::counts($request, $response)) {
                return;
            }
            [$source, $host] = self::source($request);
            $product = $request->route('product');
            $day = now('Indian/Maldives')->toDateString();
            $visitor = FunnelService::sessionHash();
            // A page with no address it came from, by a visitor already counted today, is them moving about
            // (a new tab, back, a reload): it is not a second arrival "by typing the address"
            if ($source === 'direct' && PageView::where('day', $day)->where('session_hash', $visitor)->exists()) {
                $source = null;
            }

            $user = $request->user();
            PageView::create([
                'day' => $day,
                'session_hash' => $visitor,
                'account_hash' => $user !== null ? self::accountHash((int) $user->getKey()) : null,
                'path' => mb_substr('/'.ltrim($request->path(), '/'), 0, 255),
                'area' => self::area($request),
                'who' => self::who($user),
                'island_id' => self::islandId(),
                'product_id' => $product instanceof Product ? $product->id : null,
                'source' => $source,
                'source_host' => $host,
                'device' => self::device((string) $request->userAgent()),
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** The session key that holds where this browser arrived from */
    public const SESSION_SOURCE = 'visitor_source';

    /** A person's browser (not a robot, a preview, the team or the deploy's test customer). */
    protected static function person(Request $request): bool
    {
        $agent = (string) $request->userAgent();
        $user = $request->user();

        return $agent !== '' && ! preg_match(self::ROBOTS, $agent)
            && ! in_array(strtolower((string) ($request->header('Sec-Purpose') ?? $request->header('Purpose'))), ['prefetch', 'prerender'], true)
            && ! ($user?->isStaff() ?? false) && ! ($user?->isSmokeTest() ?? false);
    }

    /**
     * Keep where the visitor arrived from in their session, the first time a page says (RecordVisit).
     * Never breaks the page.
     */
    public static function rememberSource(Request $request): void
    {
        try {
            if (! $request->isMethod('GET') || ! $request->hasSession() || $request->session()->has(self::SESSION_SOURCE) || $request->ajax() || $request->expectsJson()) {
                return;
            }
            [$source] = self::source($request);
            if ($source !== null) {
                $request->session()->put(self::SESSION_SOURCE, $source);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * An order was placed on the website: kept with where the visitor came from and the island they shop
     * for, so the admin page can say which sources and islands turn into orders. Once per order.
     */
    public static function recordOrder(Order $order, Request $request): void
    {
        try {
            if (! self::person($request)) {
                return;
            }
            $source = $request->hasSession() ? (string) $request->session()->get(self::SESSION_SOURCE, 'direct') : 'direct';
            VisitorOrder::firstOrCreate(['order_id' => $order->getKey()], [
                'day' => now('Indian/Maldives')->toDateString(),
                'session_hash' => FunnelService::sessionHash(),
                'total' => round((float) $order->total_amount, 2),
                'source' => array_key_exists($source, self::SOURCE_NAMES) ? $source : 'other',
                'island_id' => self::islandId(),
                'who' => self::who($request->user()),
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Something typed in the search box, and how many products it found. */
    public static function recordSearch(string $term, int $results, Request $request): void
    {
        try {
            $term = mb_substr(mb_strtolower(trim(preg_replace('/\s+/u', ' ', $term) ?? '')), 0, 100);
            // The first page of a search only: turning its pages or sorting it is the same search
            if ($term === '' || (int) $request->query('page', 1) > 1 || ! self::person($request)) {
                return;
            }
            SiteSearch::create(['day' => now('Indian/Maldives')->toDateString(), 'session_hash' => FunnelService::sessionHash(), 'term' => $term, 'results' => max(0, $results), 'created_at' => now()]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    protected static function counts(Request $request, Response $response): bool
    {
        $agent = (string) $request->userAgent();
        $route = $request->route()?->getName() ?? '';

        return $request->isMethod('GET')
            && $response->getStatusCode() === 200
            && str_contains((string) $response->headers->get('Content-Type'), 'text/html')
            && ! $request->ajax() && ! $request->expectsJson()
            // A browser fetching a page ahead in case it is opened is not a visit, nor the offline copies the
            // site's service worker keeps (fetched in the background, not opened)
            && ! in_array(strtolower((string) ($request->header('Sec-Purpose') ?? $request->header('Purpose'))), ['prefetch', 'prerender'], true)
            // A page the visitor opened: a document, or a navigation the site's service worker fetched for them
            // (public/sw.js passes every page after the first through fetch(): its destination is then "empty",
            // its mode still "navigate"). The offline copy the worker keeps is neither.
            && (in_array(strtolower((string) $request->header('Sec-Fetch-Dest', 'document')), ['document', ''], true)
                || strtolower((string) $request->header('Sec-Fetch-Mode')) === 'navigate')
            && $route !== 'offline'
            && $agent !== '' && ! preg_match(self::ROBOTS, $agent)
            // The deploy's own test customer is not a visitor
            && ! ($request->user()?->isSmokeTest() ?? false);
    }

    /** Which part of the site the page is in: the shop, the Seller Centre or the admin area. */
    public static function area(Request $request): string
    {
        $route = $request->route()?->getName() ?? '';

        return match (true) {
            str_starts_with($route, 'admin.') => 'admin',
            str_starts_with($route, 'seller.') => 'seller',
            default => 'shop',
        };
    }

    /** Who is looking: the team, a shop, a signed-in customer or a guest. */
    public static function who(?\App\Models\User $user): string
    {
        return match (true) {
            $user === null => 'guest',
            $user->isStaff() => 'staff',
            $user->isSeller() => 'seller',
            default => 'customer',
        };
    }

    /**
     * A signed-in person as a hash that is the same every day (the session hash changes daily), so they
     * are counted once over a week or a month. It cannot be turned back into the account.
     */
    public static function accountHash(int $userId): string
    {
        return hash_hmac('sha256', 'visitor-account:'.$userId, (string) config('app.key'));
    }

    /** The island the visitor chose to shop for (the header's "Deliver to"), if any. */
    protected static function islandId(): ?int
    {
        try {
            return app(ShoppingIsland::class)->island()?->id;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Where the visitor came from: [source, the other site's address]. Null when they came from another
     * iruali page (only the page they arrived on says where they came from).
     *
     * @return array{0: ?string, 1: ?string}
     */
    public static function source(Request $request): array
    {
        $utm = strtolower(trim((string) $request->query('utm_source', '')));
        if ($utm !== '') {
            foreach (self::SOURCES as $source => $hints) {
                if ($utm === $source || str_contains($utm, rtrim($hints[0], '.')) || ($source === 'facebook' && $utm === 'fb') || ($source === 'whatsapp' && $utm === 'wa') || ($source === 'instagram' && $utm === 'ig')) {
                    return [$source, null];
                }
            }

            return ['other', mb_substr($utm, 0, 100)];
        }

        $referrer = (string) $request->headers->get('referer', '');
        $host = strtolower((string) parse_url($referrer, PHP_URL_HOST));
        if ($host === '') {
            return ['direct', null];
        }
        $own = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        $host = preg_replace('/^(www\.|m\.|l\.|lm\.|mobile\.)/', '', $host) ?? $host;
        if ($host === $request->getHost() || $host === preg_replace('/^www\./', '', $own) || $host === $own) {
            return [null, null];
        }
        foreach (self::SOURCES as $source => $hints) {
            foreach ($hints as $hint) {
                if (str_ends_with($hint, '.') ? str_contains($host, $hint) : ($host === $hint || str_ends_with($host, '.'.$hint))) {
                    return [$source, null];
                }
            }
        }

        return ['other', mb_substr($host, 0, 100)];
    }

    public static function device(string $agent): string
    {
        return match (true) {
            (bool) preg_match('/ipad|tablet|kindle|silk|playbook|(android(?!.*mobile))/i', $agent) => 'tablet',
            (bool) preg_match('/mobi|iphone|ipod|android|phone/i', $agent) => 'phone',
            default => 'computer',
        };
    }

    /**
     * The numbers for the admin page over the last $days days (1 is today): visitors (each counted once a
     * day), pages seen, a row per day, the most seen pages, where visitors came from and their devices.
     *
     * @return array{days: int, visitors: int, views: int, daily: Collection<string, array{visitors: int, views: int}>, pages: Collection<int, \stdClass>, sources: Collection<int, \stdClass>, others: Collection<int, \stdClass>, devices: Collection<array-key, int>}
     */
    public static function report(int $days): array
    {
        $days = max(1, $days);
        $from = now('Indian/Maldives')->subDays($days - 1)->toDateString();
        $all = fn () => PageView::query()->where('day', '>=', $from)->toBase();
        // The shop's visitors: storefront pages, by anyone but the team
        $base = fn () => $all()->where('area', 'shop')->where('who', '!=', 'staff');

        $perDay = $base()->select('day', DB::raw('COUNT(DISTINCT session_hash) as visitors'), DB::raw('COUNT(*) as views'))->groupBy('day')->get()
            ->keyBy(fn ($row) => substr((string) $row->day, 0, 10));
        $daily = collect(range($days - 1, 0))->mapWithKeys(function (int $back) use ($perDay) {
            $day = now('Indian/Maldives')->subDays($back)->toDateString();

            return [$day => ['visitors' => (int) ($perDay[$day]->visitors ?? 0), 'views' => (int) ($perDay[$day]->views ?? 0)]];
        });

        $pages = $base()->select('path', DB::raw('MAX(product_id) as product_id'), DB::raw('COUNT(*) as views'), DB::raw('COUNT(DISTINCT session_hash) as visitors'))
            ->groupBy('path')->orderByDesc('views')->limit(15)->get();
        $products = Product::withTrashed()->whereIn('id', $pages->pluck('product_id')->filter())->get()->keyBy('id');
        $pages->each(fn ($row) => $row->product = $row->product_id ? ($products[$row->product_id] ?? null) : null);

        // A visitor per source (the hash changes daily, so one a day): where they came from on the page they arrived on
        $sources = $base()->whereNotNull('source')->select('source', DB::raw('COUNT(DISTINCT session_hash) as visitors'))
            ->groupBy('source')->orderByDesc('visitors')->get();
        $others = $base()->where('source', 'other')->whereNotNull('source_host')->select('source_host', DB::raw('COUNT(DISTINCT session_hash) as visitors'))
            ->groupBy('source_host')->orderByDesc('visitors')->limit(10)->get();
        $devices = $base()->select('device', DB::raw('COUNT(DISTINCT session_hash) as visitors'))->groupBy('device')->pluck('visitors', 'device')
            ->map(fn ($n) => (int) $n);

        // Who the shop's visitors were (a visit is one person on one day)
        // (someone signed in is told by their account, so signing in again or a second device is not a second person)
        $people = $base()->select('who', 'day', DB::raw('COUNT(DISTINCT COALESCE(account_hash, session_hash)) as visitors'))->groupBy('who', 'day')->get()
            ->groupBy('who')->map(fn ($rows) => (int) $rows->sum('visitors'));
        // Signed-in people counted once over the whole period (their hash does not change from day to day)
        $signedIn = (int) $base()->whereNotNull('account_hash')->distinct()->count('account_hash');
        // The Seller Centre and the admin area, apart: people (once over the period), visits (a person on a day), pages
        $areas = [];
        foreach (['seller', 'admin'] as $area) {
            $row = $all()->where('area', $area)->selectRaw('COUNT(DISTINCT account_hash) as people, COUNT(*) as views')->first();
            $visits = (int) $all()->where('area', $area)->select('day', DB::raw('COUNT(DISTINCT COALESCE(account_hash, session_hash)) as visitors'))->groupBy('day')->pluck('visitors', 'day')->map(fn ($n) => (int) $n)->sum();
            $areas[$area] = ['people' => (int) ($row->people ?? 0), 'visits' => $visits, 'views' => (int) ($row->views ?? 0)];
        }
        // The team looking at the shop itself: left out of the visitors above
        $areas['staff_shop'] = (int) $all()->where('area', 'shop')->where('who', 'staff')->count();
        // The island visitors shop for (chosen in the header), and the atolls those islands are in
        $byIsland = $base()->select('island_id', DB::raw('COUNT(DISTINCT session_hash) as visitors'), DB::raw('COUNT(*) as views'))->groupBy('island_id')->orderByDesc('visitors')->get();
        $names = \App\Models\Island::query()->whereIn('id', $byIsland->pluck('island_id')->filter())->get()->keyBy('id');
        $islands = $byIsland->whereNotNull('island_id')->map(fn ($row) => (object) ['island' => (isset($names[$row->island_id]) ? (string) $names[$row->island_id]->localized_name : 'Island #'.$row->island_id), 'atoll' => (string) ($names[$row->island_id]->atoll ?? ''), 'visitors' => (int) $row->visitors, 'views' => (int) $row->views])->values();
        $atolls = $islands->groupBy('atoll')->map(fn ($rows, $atoll) => (object) ['atoll' => $atoll !== '' ? $atoll : 'Other', 'visitors' => (int) $rows->sum('visitors')])->sortByDesc('visitors')->values();

        // Orders visitors placed, by where they came from and by the island they shop for
        $orders = VisitorOrder::query()->where('day', '>=', $from)->toBase();
        $ordersBySource = (clone $orders)->select('source', DB::raw('COUNT(*) as orders'), DB::raw('COALESCE(SUM(total), 0) as revenue'))->groupBy('source')->get()->keyBy('source');
        $sourceRows = $sources->pluck('visitors', 'source')->map(fn ($n) => (int) $n);
        $bySource = collect(array_keys(self::SOURCE_NAMES))->filter(fn (string $key) => isset($sourceRows[$key]) || isset($ordersBySource[$key]))->map(function (string $key) use ($sourceRows, $ordersBySource) {
            $visitors = (int) ($sourceRows[$key] ?? 0);
            $placed = (int) ($ordersBySource[$key]->orders ?? 0);

            return (object) ['source' => $key, 'visitors' => $visitors, 'orders' => $placed, 'revenue' => (float) ($ordersBySource[$key]->revenue ?? 0), 'rate' => $visitors > 0 ? round(min($placed, $visitors) / $visitors * 100, 1) : null];
        })->sortByDesc('orders')->values();
        $ordersByIsland = (clone $orders)->select('island_id', DB::raw('COUNT(*) as orders'), DB::raw('COALESCE(SUM(total), 0) as revenue'))->groupBy('island_id')->get()->keyBy(fn ($row) => (int) $row->island_id);
        $visitorsByIsland = $byIsland->keyBy(fn ($row) => (int) $row->island_id);
        $islandIds = $ordersByIsland->keys()->merge($visitorsByIsland->keys())->unique()->filter()->values();
        $names = $names->union(\App\Models\Island::query()->whereIn('id', $islandIds->diff($names->keys()))->get()->keyBy('id'));
        $islandOrders = $islandIds->map(function (int $id) use ($names, $ordersByIsland, $visitorsByIsland) {
            $visitors = (int) ($visitorsByIsland[$id]->visitors ?? 0);
            $placed = (int) ($ordersByIsland[$id]->orders ?? 0);

            return (object) ['island' => isset($names[$id]) ? (string) $names[$id]->localized_name : 'Island #'.$id, 'atoll' => (string) ($names[$id]->atoll ?? ''), 'visitors' => $visitors, 'orders' => $placed, 'revenue' => (float) ($ordersByIsland[$id]->revenue ?? 0), 'rate' => $visitors > 0 ? round(min($placed, $visitors) / $visitors * 100, 1) : null];
        })->sortByDesc('orders')->take(15)->values();
        $placed = (int) (clone $orders)->count();

        // The hours of the day visitors come (Maldives time): a visitor counts once in each hour of a day they were about
        $hour = DB::connection()->getDriverName() === 'sqlite' ? "CAST(strftime('%H', created_at) AS INTEGER)" : 'HOUR(created_at)';
        $perHour = $base()->select(DB::raw($hour.' as hour'), 'day', DB::raw('COUNT(DISTINCT session_hash) as visitors'))->groupBy('hour', 'day')->get()
            ->groupBy(fn ($row) => (int) $row->hour)->map(fn ($rows) => (int) $rows->sum('visitors'));
        $hours = collect(range(0, 23))->mapWithKeys(fn (int $h) => [$h => (int) ($perHour[$h] ?? 0)]);

        // What visitors searched for, and what they searched for and did not find
        $searches = SiteSearch::query()->where('day', '>=', $from)->toBase();
        $topSearches = (clone $searches)->select('term', DB::raw('COUNT(*) as times'), DB::raw('MIN(results) as results'))->groupBy('term')->orderByDesc('times')->limit(15)->get();
        $notFound = (clone $searches)->where('results', 0)->select('term', DB::raw('COUNT(*) as times'))->groupBy('term')->orderByDesc('times')->limit(15)->get();

        return [
            'placed' => $placed,
            'by_source' => $bySource,
            'island_orders' => $islandOrders,
            'hours' => $hours,
            'searches' => $topSearches,
            'not_found' => $notFound,
            'search_count' => (int) (clone $searches)->count(),
            'people' => $people,
            'signed_in' => $signedIn,
            'areas' => $areas,
            'islands' => $islands->take(15)->values(),
            'atolls' => $atolls,
            'no_island' => (int) ($byIsland->firstWhere('island_id', null)->visitors ?? 0),
            'days' => $days,
            'visitors' => (int) $daily->sum('visitors'),
            'views' => (int) $daily->sum('views'),
            'daily' => $daily,
            'pages' => $pages,
            'sources' => $sources,
            'others' => $others,
            'devices' => $devices,
        ];
    }

    public static function prune(): int
    {
        $before = now('Indian/Maldives')->subDays(self::RETENTION_DAYS)->toDateString();
        VisitorOrder::where('day', '<', $before)->delete();
        SiteSearch::where('day', '<', $before)->delete();

        return PageView::where('day', '<', $before)->delete();
    }
}
