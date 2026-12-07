<?php

namespace App\Services;

use App\Models\PageView;
use App\Models\Product;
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

            PageView::create([
                'day' => $day,
                'session_hash' => $visitor,
                'path' => mb_substr('/'.ltrim($request->path(), '/'), 0, 255),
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
            && in_array(strtolower((string) $request->header('Sec-Fetch-Dest', 'document')), ['document', ''], true)
            && $route !== 'offline'
            && $agent !== '' && ! preg_match(self::ROBOTS, $agent)
            && ! str_starts_with($route, 'admin.') && ! str_starts_with($route, 'seller.')
            && ! ($request->user()?->isStaff() ?? false);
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
        $base = fn () => PageView::query()->where('day', '>=', $from)->toBase();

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

        return [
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
        return PageView::where('day', '<', now('Indian/Maldives')->subDays(self::RETENTION_DAYS)->toDateString())->delete();
    }
}
