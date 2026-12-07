<?php

namespace App\Support;

use App\Models\ErrorEvent;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\Product;
use App\Models\ReturnRequest;
use App\Models\Setting;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * "What needs a human today": one row per thing waiting for staff, with a count and the page
 * that deals with it. Shown at /admin/inbox and as a badge in the admin nav.
 *
 * Other features add rows from a service provider:
 *
 *   AdminInbox::register('disputes', fn () => [
 *       'label' => 'Open disputes', 'count' => Dispute::open()->count(),
 *       'route' => 'admin.disputes', 'severity' => 'warn',
 *   ]);
 *
 * A row's "route" is also what decides whether a staff member sees it (config/staff.php);
 * "url" may be given instead of letting it default to route($route).
 *
 * @phpstan-type Item array{key: string, label: string, count: int, url: string, route: string, severity: 'info'|'warn'|'danger'}
 */
class AdminInbox
{
    /** @var array<string, Closure> */
    protected static array $providers = [];

    protected static bool $builtInRegistered = false;

    /** @var array<int, Item>|null memo for the current request */
    protected static ?array $memo = null;

    public static function register(string $key, Closure $provider): void
    {
        static::$providers[$key] = $provider;
        static::$memo = null;
    }

    public static function forget(string $key): void
    {
        unset(static::$providers[$key]);
        static::$memo = null;
    }

    /**
     * Every row, evaluated once per request. A provider that throws is reported and skipped.
     *
     * @return array<int, Item>
     */
    public static function all(): array
    {
        static::registerBuiltIn();

        if (static::$memo !== null) {
            return static::$memo;
        }

        $items = [];
        foreach (static::$providers as $key => $provider) {
            try {
                $row = $provider();
                $route = (string) ($row['route'] ?? '');
                $items[] = [
                    'key' => $key,
                    'label' => (string) ($row['label'] ?? $key),
                    'count' => max(0, (int) ($row['count'] ?? 0)),
                    'route' => $route,
                    'url' => (string) ($row['url'] ?? ($route && \Illuminate\Support\Facades\Route::has($route) ? route($route) : '#')),
                    'severity' => in_array($row['severity'] ?? null, ['info', 'warn', 'danger'], true) ? $row['severity'] : 'info',
                ];
            } catch (Throwable $e) {
                report($e);
            }
        }

        return static::$memo = $items;
    }

    /**
     * The rows this staff member may open.
     *
     * @return array<int, Item>
     */
    public static function items(?User $user = null): array
    {
        $user ??= auth()->user();

        return array_values(array_filter(static::all(), fn ($item) => $item['route'] === '' || StaffAccess::can($item['route'], $user)));
    }

    /** Total count across the rows this staff member may open (the nav badge). */
    public static function total(?User $user = null): int
    {
        return array_sum(array_column(static::items($user), 'count'));
    }

    /** @internal tests */
    public static function reset(): void
    {
        static::$providers = [];
        static::$builtInRegistered = false;
        static::$memo = null;
    }

    protected static function registerBuiltIn(): void
    {
        if (static::$builtInRegistered) {
            return;
        }
        static::$builtInRegistered = true;

        $builtIn = [
            'sellers_pending' => fn () => [
                'label' => 'Shops awaiting approval',
                'count' => User::whereHas('roles', fn ($q) => $q->where('name', 'seller'))->where('seller_approved', false)->count(),
                'route' => 'admin.sellers', 'severity' => 'warn',
            ],
            'products_pending' => fn () => [
                'label' => 'Products pending review',
                // (not iruali's own hidden products, such as the travel eSIM one: they are never on the Products page)
                'count' => Product::notSystem()->where('is_active', false)->whereNull('approved_at')->whereNull('rejected_at')->whereNull('item_request_id')->count(),
                'route' => 'admin.products', 'severity' => 'info',
            ],
            // A shop's edits to live products (ProductReviewService): shoppers see the approved version until then
            'product_changes' => fn () => [
                'label' => 'Product edits waiting for review',
                'count' => \App\Models\ProductChangeRequest::pending()->whereHas('product')->count(),
                'route' => 'admin.product-changes', 'severity' => 'info',
            ],
            // Customers asking us to bring an item, not priced yet (ItemRequestService)
            'item_requests' => fn () => [
                'label' => 'Item requests waiting for a price',
                'count' => \App\Models\ItemRequest::where('status', \App\Models\ItemRequest::NEW)->count(),
                'route' => 'admin.item-requests', 'severity' => 'info',
            ],
            // Bank transfers with a slip to check (ManualPaymentService)
            'transfers_to_check' => fn () => [
                'label' => 'Bank transfers to check',
                'count' => Order::where('payment_method', \App\Services\ManualPaymentService::TRANSFER)->where('payment_status', '!=', 'paid')
                    ->where('status', '!=', 'cancelled')->whereNotNull('payment_slip_uploaded_at')->count(),
                'route' => 'admin.orders', 'severity' => 'warn',
            ],
            // orders:alert-late
            'orders_not_started' => fn () => [
                'label' => 'Orders not started by the shop in time',
                'count' => \App\Console\Commands\AlertLateOrders::unstarted()->count(),
                'route' => 'admin.orders', 'severity' => 'warn',
            ],
            'orders_past_delivery' => fn () => [
                'label' => 'Orders past their delivery date',
                'count' => \App\Console\Commands\AlertLateOrders::overdue()->count(),
                'route' => 'admin.orders', 'severity' => 'warn',
            ],
            // Pay later (CreditService)
            'credit_overdue' => fn () => [
                'label' => 'Pay-later invoices overdue',
                'count' => \App\Models\Order::where('payment_method', \App\Services\CreditService::METHOD)->where('payment_status', '!=', 'paid')
                    ->where('status', '!=', 'cancelled')->whereDate('credit_due_on', '<', today())->count(),
                'route' => 'admin.orders', 'severity' => 'danger',
            ],
            'refunds_due' => fn () => [
                'label' => 'Refunds due',
                'count' => Order::where('refund_status', 'due')->count(),
                'route' => 'admin.returns', 'severity' => 'danger',
            ],
            'returns_open' => fn () => [
                'label' => 'Open return requests',
                'count' => ReturnRequest::whereIn('status', ['requested', 'approved'])->count(),
                'route' => 'admin.returns', 'severity' => 'warn',
            ],
            'bml_failed' => fn () => [
                'label' => 'BML payments failed (24 h)',
                'count' => PaymentTransaction::whereIn('state', PaymentTransaction::FINAL_FAILED)->where('updated_at', '>=', now()->subDay())->count(),
                'route' => 'admin.orders', 'severity' => 'warn',
            ],
            'low_stock_best_sellers' => fn () => [
                'label' => 'Best sellers almost out of stock',
                'count' => static::lowStockBestSellers(),
                'route' => 'admin.products', 'severity' => 'warn',
            ],
            // The bot used by another site, or the team's group gone (Admin → Telegram, Team alerts)
            'telegram_problem' => fn () => [
                'label' => 'Telegram needs a look',
                'count' => (int) ((string) Setting::get('telegram_taken_by') !== '') + (int) ((string) Setting::get('telegram_group_problem') !== ''),
                'route' => (string) Setting::get('telegram_taken_by') !== '' ? 'admin.telegram' : 'admin.alerts', 'severity' => 'warn',
            ],
            'errors_unresolved' => fn () => [
                'label' => 'Unresolved errors',
                'count' => ErrorEvent::unresolved()->count(),
                'route' => 'admin.errors', 'severity' => 'danger',
            ],
        ];

        // Built-in rows go first; rows registered earlier by other providers keep their place after them
        static::$providers = $builtIn + static::$providers;
    }

    /** Of the 20 best-selling products of the last 30 days, how many have 3 or fewer left. */
    public static function lowStockBestSellers(int $top = 20, int $threshold = 3): int
    {
        $bestSellers = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.created_at', '>=', now()->subDays(30))
            ->where('orders.status', '!=', 'cancelled')
            ->whereNull('orders.deleted_at')
            ->groupBy('order_items.product_id')
            ->orderByRaw('SUM(order_items.quantity) DESC')
            ->limit($top)
            ->pluck('order_items.product_id');

        if ($bestSellers->isEmpty()) {
            return 0;
        }

        return Product::whereIn('id', $bestSellers)->where('stock_quantity', '<=', $threshold)->count();
    }
}
