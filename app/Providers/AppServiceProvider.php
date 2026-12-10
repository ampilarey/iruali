<?php

namespace App\Providers;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Services\CartService;
use App\Services\DiscountService;
use App\Services\OrderService;
use App\Services\SeoService;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(CartService::class);
        $this->app->singleton(DiscountService::class);
        $this->app->singleton(OrderService::class);
        // Web push client with the site's VAPID keys (config/webpush.php)
        $this->app->bind(\Minishlink\WebPush\WebPush::class, fn () => \App\Notifications\Channels\WebPushChannel::client());
        $this->app->bind(\App\Support\SmokeFetcher::class, \App\Support\HttpSmokeFetcher::class);
        // Business tools: the shop a request or job works on, fresh for each one
        $this->app->scoped(\App\Business\Support\BusinessContext::class);
    }

    /**
     * Proxies allowed to set X-Forwarded-* (config('app.trusted_proxies'); the headers are chosen in
     * bootstrap/app.php, whose middleware callback runs before .env is loaded on a web request).
     */
    public static function trustProxies(): void
    {
        $trusted = (string) config('app.trusted_proxies', '127.0.0.1');
        \Illuminate\Http\Middleware\TrustProxies::at($trusted === '*' ? '*' : array_values(array_filter(array_map('trim', explode(',', $trusted)))));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Markdown mail: names and text people typed (a product, a shop) are escaped, not read as
        // Markdown, so they cannot add links or formatting to an email
        \Illuminate\Mail\Markdown::withSecuredEncoding();

        // <script @nonce>: the per-request Content-Security-Policy nonce (SecurityHeaders). Every inline
        // script written in Blade carries it; a script injected through user content would not.
        // Registered once the Blade compiler is made, not at boot: `composer install` boots the app
        // (package:discover) before storage/framework/views exists, and making the compiler then fails.
        $this->callAfterResolving('blade.compiler', fn (\Illuminate\View\Compilers\BladeCompiler $blade) => $blade->directive(
            'nonce', fn () => '<?php echo \'nonce="\'.e(\Illuminate\Support\Facades\Vite::cspNonce() ?? \'\').\'"\'; ?>'
        ));

        if ($this->app->isProduction()) {
            \Illuminate\Support\Facades\URL::forceScheme('https');
        }

        self::trustProxies();

        // API: 60 requests a minute per user (or per IP when signed out); sign-in routes are tighter in routes/api.php
        \Illuminate\Support\Facades\RateLimiter::for('api', fn (\Illuminate\Http\Request $request) => \Illuminate\Cache\RateLimiting\Limit::perMinute(60)->by($request->user()?->id ?: $request->ip()));

        // A guest's cart follows them into their account when they sign in
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Auth\Events\Login::class, fn ($event) => app(CartService::class)->mergeGuestCart($event->user));
        // What they bought as a guest (their proven email, or an eSIM with their proven mobile) comes to the account
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Auth\Events\Login::class, function ($event) {
            if ($event->user instanceof \App\Models\User) {
                $event->user->endProvisional(); // an account made at an eSIM purchase: its owner is in
                $event->user->attachGuestOrders();
            }
        });

        // Dhivehi switched off (Admin → Settings): a notification meant for Dhivehi (a stored alert's
        // language, say) goes out in English. The sender restores the language after it.
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Notifications\Events\NotificationSending::class, function () {
            $locale = app()->getLocale();
            if (\App\Services\LocalizationService::usable($locale) !== $locale) {
                app()->setLocale(\App\Services\LocalizationService::getFallbackLocale());
            }
        });
        // The nightly backup failed: a team alert as well as the backup package's email
        \Illuminate\Support\Facades\Event::listen(\Spatie\Backup\Events\BackupHasFailed::class, function ($event) {
            \App\Support\TeamAlerts::send('backup_failed', 'iruali: the backup failed: '.\Illuminate\Support\Str::limit($event->exception->getMessage(), 150));
        });
        // Business tools hears orders, payments and payouts only through events (app/Events), after commit
        \Illuminate\Support\Facades\Event::subscribe(\App\Business\Listings\ListingFollower::class);
        // A closed shop with Business tools records is told where to see and download them (part 13)
        \Illuminate\Support\Facades\Event::listen(\App\Events\ShopClosed::class, [\App\Business\Billing\ClosedShopNotice::class, 'handle']);
        // Admin → Sample data keeps finding the generic demo products when admin@example.com is renamed
        User::updated(fn (User $user) => \App\Support\DemoData::rememberRenamedAdmin($user));

        // Dhivehi storefront URLs carry a /dv prefix (routes/web.php group + LocalePrefix middleware)
        \App\Support\LocaleUrl::register();

        // Share SEO data with all views
        View::composer('layouts.app', function ($view) {
            // An error page (404, 403...) never describes the record in the address: a 404 for
            // /shops/{id} of a customer, or an unlisted product, must not put its name in the title
            $seo = isset($view->getData()['exception']) ? SeoService::getDefault() : $this->getSeoData();
            $view->with('seo', $seo);
        });

        // Departments for the header menu, and the shopper's cart and wishlist counts
        View::composer('layouts.app', function ($view) {
            $user = auth()->user();

            $view->with([
                'navDepartments' => Category::navDepartments()->sortBy(fn ($c) => $c->localized_name)->values(),
                'cartCount' => app(CartService::class)->count(),
                'wishlistCount' => $user ? \App\Models\Wishlist::where('user_id', $user->id)->count() : 0,
            ]);
        });

        // Admin inbox: brands shops added that nobody has checked yet
        \App\Support\AdminInbox::register('brands', fn () => [
            'label' => 'Brands to review',
            'count' => \App\Models\Brand::whereNull('reviewed_at')->count(),
            'route' => 'admin.brands',
            'url' => route('admin.brands', ['show' => 'review']),
            'severity' => 'info',
        ]);

        // Admin inbox: shops asking for the listing helper (docs/AI_LISTING_BUILD.md, Part 5)
        \App\Support\AdminInbox::register('listing_helper_requests', fn () => [
            'label' => 'Shops asking for the listing helper',
            'count' => \App\Models\User::where('ai_listings_allowed', false)->whereNotNull('ai_listings_requested_at')->count(),
            'route' => 'admin.listing-helper',
            'url' => route('admin.listing-helper').'#helper-shops',
            'severity' => 'info',
        ]);

        // Admin inbox: shops asking for a Business tools feature (off, or read-only), and features read-only for an unpaid fee
        \App\Support\AdminInbox::register('business_requests', fn () => [
            'label' => 'Shops asking for Business tools',
            'count' => \App\Business\Billing\ShopFeature::where('state', '!=', 'on')->whereNotNull('asked_at')->count(),
            'route' => 'admin.business.index',
            'severity' => 'info',
        ]);
        \App\Support\AdminInbox::register('business_unpaid', fn () => [
            'label' => 'Business tools paused for an unpaid fee',
            'count' => \App\Business\Billing\ShopFeature::whereNotNull('held_at')->count(),
            'route' => 'admin.business.index',
            'severity' => 'warn',
        ]);

        // Temporarily disabled for debugging
        // $this->app->register(\App\Providers\ViteServiceProvider::class);
    }

    /**
     * Get SEO data based on current route and model
     */
    private function getSeoData(): array
    {
        $route = Route::current();

        if (! $route) {
            return SeoService::getDefault();
        }

        $routeName = $route->getName();
        $routeParameters = $route->parameters();

        // Product detail page
        if ($routeName === 'products.show' && isset($routeParameters['product'])) {
            $product = $routeParameters['product'];
            if ($product instanceof Product) {
                return SeoService::forProduct($product);
            }
        }

        // Category detail page
        if ($routeName === 'categories.show' && isset($routeParameters['category'])) {
            $category = $routeParameters['category'];
            if ($category instanceof Category) {
                return SeoService::forCategory($category);
            }
        }

        // Brand page (BrandController puts the brand on the route) and the brands directory
        if ($routeName === 'brands.show' && ($routeParameters['brand'] ?? null) instanceof \App\Models\Brand) {
            return SeoService::forBrand($routeParameters['brand']);
        }
        if ($routeName === 'brands.index') {
            return SeoService::forBrandDirectory();
        }

        // Seller shop page
        if ($routeName === 'sellers.show' && isset($routeParameters['seller'])) {
            $seller = $routeParameters['seller'];
            if ($seller instanceof User && $seller->isSeller()) {
                return SeoService::forUser($seller);
            }
        }

        // Search results page
        if ($routeName === 'search') {
            $query = request()->get('q', '');
            $totalResults = request()->get('total', 0);

            return SeoService::forSearch($query, $totalResults);
        }

        // Shop page
        if ($routeName === 'shop') {
            return [
                'title' => 'Shop - iruali',
                'description' => 'Discover amazing products on iruali. Shop the latest collections, flash sales, and deals from top sellers in the Maldives.',
                'keywords' => 'shop, iruali, Maldives, e-commerce, online shopping, products, deals',
                'og_title' => 'Shop - iruali',
                'og_description' => 'Discover amazing products on iruali. Shop the latest collections, flash sales, and deals from top sellers in the Maldives.',
                'og_type' => 'website',
                'og_image' => asset('images/og-image.png'),
                'twitter_title' => 'Shop - iruali',
                'twitter_description' => 'Discover amazing products on iruali. Shop the latest collections, flash sales, and deals from top sellers in the Maldives.',
                'twitter_image' => asset('images/og-image.png'),
                'canonical_url' => route('shop'),
                'schema' => null,
            ];
        }

        // Products listing page
        if ($routeName === 'products.index') {
            return [
                'title' => 'All Products - iruali',
                'description' => 'Browse all products on iruali. Find the best deals, latest arrivals, and popular items from trusted sellers in the Maldives.',
                'keywords' => 'products, iruali, Maldives, e-commerce, online shopping, all products',
                'og_title' => 'All Products - iruali',
                'og_description' => 'Browse all products on iruali. Find the best deals, latest arrivals, and popular items from trusted sellers in the Maldives.',
                'og_type' => 'website',
                'og_image' => asset('images/og-image.png'),
                'twitter_title' => 'All Products - iruali',
                'twitter_description' => 'Browse all products on iruali. Find the best deals, latest arrivals, and popular items from trusted sellers in the Maldives.',
                'twitter_image' => asset('images/og-image.png'),
                'canonical_url' => route('products.index'),
                'schema' => null,
            ];
        }

        // Categories listing page
        if ($routeName === 'categories.index') {
            return [
                'title' => 'Categories - iruali',
                'description' => 'Explore product categories on iruali. Find exactly what you\'re looking for with our organized collection of products from the Maldives.',
                'keywords' => 'categories, iruali, Maldives, e-commerce, product categories',
                'og_title' => 'Categories - iruali',
                'og_description' => 'Explore product categories on iruali. Find exactly what you\'re looking for with our organized collection of products from the Maldives.',
                'og_type' => 'website',
                'og_image' => asset('images/og-image.png'),
                'twitter_title' => 'Categories - iruali',
                'twitter_description' => 'Explore product categories on iruali. Find exactly what you\'re looking for with our organized collection of products from the Maldives.',
                'twitter_image' => asset('images/og-image.png'),
                'canonical_url' => route('categories.index'),
                'schema' => null,
            ];
        }

        // Default SEO data
        return SeoService::getDefault();
    }
}
