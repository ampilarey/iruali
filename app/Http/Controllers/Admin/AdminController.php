<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\OrderService;
use App\Services\PaymentService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

class AdminController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
    }

    /**
     * Check if the authenticated user has admin role
     */
    private function checkAdminRole()
    {
        // Staff (admin, support, finance, catalogue): which of these pages each role may open is enforced
        // per route by the StaffAccess middleware on the admin group (config/staff.php).
        if (! auth()->check() || ! auth()->user()->isStaff()) {
            abort(403, 'Access denied. Admin role required.');
        }
    }

    public function dashboard()
    {
        $this->checkAdminRole();

        $stats = [
            'total_users' => User::withoutSmokeTests()->count(),
            'total_sellers' => User::whereHas('roles', function ($q) {
                $q->where('name', 'seller');
            })->count(),
            'total_products' => Product::count(),
            'total_orders' => Order::withoutSmokeTests()->count(),
            'pending_sellers' => User::whereHas('roles', fn ($q) => $q->where('name', 'seller'))->where('seller_approved', false)->count(),
            'pending_products' => Product::where('is_active', false)->whereNull('item_request_id')->count(),
        ];

        // "Today": what came in and what was paid, for those who may see the money (Analytics)
        $today = null;
        if (\App\Support\StaffAccess::can('admin.analytics')) {
            $paid = fn ($from, $to = null) => (float) Order::withoutSmokeTests()->where('payment_status', 'paid')->where('status', '!=', 'cancelled')
                ->where('paid_at', '>=', $from)->when($to, fn ($q) => $q->where('paid_at', '<', $to))->sum('total_amount');
            $waiting = Order::withoutSmokeTests()->whereIn('payment_method', \App\Services\ManualPaymentService::METHODS)
                ->whereNotIn('payment_status', ['paid'])->whereNotIn('status', ['cancelled']);
            $today = [
                'orders' => Order::withoutSmokeTests()->where('created_at', '>=', now()->startOfDay())->count(),
                'sales' => $paid(now()->startOfDay()),
                'yesterday' => $paid(now()->subDay()->startOfDay(), now()->startOfDay()),
                'week' => $paid(now()->subDays(6)->startOfDay()),
                'waiting_count' => (clone $waiting)->count(),
                'waiting_amount' => (float) (clone $waiting)->sum('total_amount'),
            ];
        }

        $recent_users = User::latest()->take(5)->get();
        $recent_orders = Order::with(['user', 'esim'])->latest()->take(6)->get();
        $pending_sellers = User::whereHas('roles', fn ($q) => $q->where('name', 'seller'))
            ->where('seller_approved', false)
            ->get();

        // "System status" panel: the same checks as php artisan iruali:ready (offline, cached 5 minutes), admins only
        $readyChecks = auth()->user()->hasRole('admin') ? \App\Support\ReadyChecks::cached() : [];
        $launchChecks = auth()->user()->hasRole('admin') ? (new \App\Support\LaunchChecks)->run() : [];

        return view('admin.dashboard', compact('stats', 'today', 'recent_users', 'recent_orders', 'pending_sellers', 'readyChecks', 'launchChecks'));
    }

    public function sellers()
    {
        $this->checkAdminRole();

        $sellers = User::whereHas('roles', function ($q) {
            $q->where('name', 'seller');
        })->with(['roles', 'businessVerification', 'homeIsland'])
            ->orderBy('seller_approved') // pending applications first
            ->latest('seller_applied_at')
            ->paginate(10);
        $performance = app(\App\Services\SellerPerformanceService::class)->summaryFor($sellers->pluck('id'));

        return view('admin.sellers.index', compact('sellers', 'performance'));
    }

    public function approveSeller($id)
    {
        $this->checkAdminRole();

        $seller = User::findOrFail($id);
        // iruali's team runs the website and never sells (an admin account may be iruali's own shop)
        if (! $seller->maySell()) {
            return redirect()->back()->with('error', 'This is an iruali team account (support, finance or catalogue), so it cannot be a shop. The shop must apply with an account of its own.');
        }
        $seller->forceFill([
            'status' => 'active',
            'is_seller' => true,
            'seller_approved' => true,
            'seller_approved_at' => now(),
        ])->save();
        \App\Support\Audit::record('seller.approved', $seller, ['business_name' => $seller->business_name]);

        return redirect()->back()->with('success', 'Seller approved successfully.');
    }

    public function rejectSeller($id)
    {
        $this->checkAdminRole();

        $seller = User::findOrFail($id);
        $sellerRole = Role::where('name', 'seller')->first();
        if ($sellerRole) {
            $seller->roles()->detach($sellerRole->id);
        }
        $seller->forceFill([
            'is_seller' => false,
            'seller_approved' => false,
            'seller_approved_at' => null,
        ])->save();
        // No seller access, so nothing of theirs stays on sale (as for a suspension)
        $deactivated = Product::where('seller_id', $seller->id)->where('is_active', true)->update(['is_active' => false]);
        \App\Support\Audit::record('seller.rejected', $seller, ['business_name' => $seller->business_name, 'products_deactivated' => $deactivated]);

        return redirect()->back()->with('success', 'Seller application rejected.');
    }

    /**
     * Suspend a seller: the account is marked suspended and every product in
     * their shop is deactivated so nothing of theirs stays on sale.
     */
    public function suspendSeller($id)
    {
        $this->checkAdminRole();

        $seller = User::findOrFail($id);
        $seller->forceFill(['status' => 'suspended'])->save(); // status is deliberately not mass-assignable
        Product::where('seller_id', $seller->id)->update(['is_active' => false]);
        \App\Support\Audit::record('seller.suspended', $seller, ['business_name' => $seller->business_name]);

        return redirect()->back()->with('success', 'Seller suspended and their products deactivated.');
    }

    public function users()
    {
        $this->checkAdminRole();

        // Search by name, email or phone (spaces and dashes in the phone ignored)
        $search = trim((string) request('q'));
        $users = User::with('roles')
            ->when($search !== '', function ($query) use ($search) {
                $digits = preg_replace('/[^0-9]/', '', $search);
                $query->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%")
                    ->when(strlen($digits) >= 3, fn ($q) => $q->orWhereRaw("REPLACE(REPLACE(phone, ' ', ''), '-', '') like ?", ["%{$digits}%"])));
            })
            ->latest()
            ->paginate(20)
            ->withQueryString();

        return view('admin.users.index', compact('users', 'search'));
    }

    public function products()
    {
        $this->checkAdminRole();

        // What needs an admin first: new products waiting for approval and live ones with an edit waiting,
        // then the newest
        $products = Product::notSystem()->with(['category', 'seller', 'pendingChange'])
            ->orderByRaw('CASE WHEN is_active = 0 OR EXISTS (SELECT 1 FROM product_change_requests c WHERE c.product_id = products.id AND c.status = ?) THEN 0 ELSE 1 END', [\App\Models\ProductChangeRequest::PENDING])
            ->latest('id')
            ->paginate(10);

        return view('admin.products.index', compact('products'));
    }

    public function approveProduct($id)
    {
        $this->checkAdminRole();

        $product = Product::findOrFail($id);
        // A customer's item request product is never put on sale (Admin → Item requests)
        abort_if($product->item_request_id !== null || $product->isSystem(), 404);
        if (app(\App\Services\OnboardingService::class)->blocksActivation($product->seller)) {
            return redirect()->back()->with('error', __('This shop has not completed its checklist yet (logo, banner, about, phone, delivery, bank account, a product), so its products cannot go live.'));
        }
        $product->update(['is_active' => true, 'approved_at' => $product->approved_at ?? now()]);
        \App\Support\Audit::record('product.approved', $product, ['name' => $product->name]);
        // A social post draft for the new product, waiting for approval (Admin → Social posts)
        if (filter_var(\App\Models\Setting::get('social_auto_drafts', 0), FILTER_VALIDATE_BOOL) && \App\Services\SocialPublisher::configuredChannels() !== []) {
            \App\Models\SocialPost::draftForProduct($product);
        }

        return redirect()->back()->with('success', 'Product approved successfully.');
    }

    public function orders()
    {
        $this->checkAdminRole();

        $orders = Order::with(['user', 'items.product'])
            ->when(request('status'), fn ($q, $status) => $q->where('status', $status))
            ->latest()
            ->paginate(15)
            ->withQueryString();

        return view('admin.orders.index', compact('orders'));
    }

    public function analytics()
    {
        $this->checkAdminRole();

        $completed = Order::withoutSmokeTests()->where('status', '!=', 'cancelled');

        $stats = [
            'total_users' => User::withoutSmokeTests()->count(),
            'total_sellers' => User::whereHas('roles', fn ($q) => $q->where('name', 'seller'))->count(),
            'total_products' => Product::count(),
            'total_orders' => Order::withoutSmokeTests()->count(),
            'revenue' => (float) (clone $completed)->sum('total_amount'),
            'revenue_30d' => (float) (clone $completed)->where('created_at', '>=', now()->subDays(30))->sum('total_amount'),
            'new_users_30d' => User::withoutSmokeTests()->where('created_at', '>=', now()->subDays(30))->count(),
        ];
        $stats['average_order'] = ($count = (clone $completed)->count()) > 0 ? $stats['revenue'] / $count : 0;

        // Monthly revenue and signups for the last 12 months (grouped in PHP to stay DB-agnostic)
        $since = now()->subMonths(11)->startOfMonth();
        $revenueByMonth = (clone $completed)->where('created_at', '>=', $since)->get(['total_amount', 'created_at'])
            ->groupBy(fn ($o) => $o->created_at->format('Y-m'))
            ->map(fn ($rows) => $rows->sum('total_amount'));
        $usersByMonth = User::where('created_at', '>=', $since)->get(['created_at'])
            ->groupBy(fn ($u) => $u->created_at->format('Y-m'))
            ->map->count();
        $months = collect(range(11, 0))->mapWithKeys(function ($i) use ($revenueByMonth, $usersByMonth) {
            $key = now()->subMonths($i)->format('Y-m');

            return [$key => ['revenue' => (float) ($revenueByMonth[$key] ?? 0), 'users' => (int) ($usersByMonth[$key] ?? 0)]];
        });

        $ordersByStatus = Order::withoutSmokeTests()->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        $salesLines = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('products', 'products.id', '=', 'order_items.product_id')
            ->where('orders.status', '!=', 'cancelled')
            ->whereNull('orders.deleted_at');

        $topProducts = (clone $salesLines)
            ->select('order_items.product_id', DB::raw('SUM(order_items.quantity) as units'), DB::raw('SUM(order_items.quantity * order_items.price) as revenue'))
            ->groupBy('order_items.product_id')
            ->orderByDesc('revenue')
            ->take(5)
            ->get();
        $productNames = Product::withTrashed()->whereIn('id', $topProducts->pluck('product_id'))->get()->keyBy('id');
        $topProducts->each(fn (OrderItem $row) => $row->setRelation('product', $productNames[$row->product_id] ?? null));

        $topSellers = (clone $salesLines)
            ->select('products.seller_id', DB::raw('SUM(order_items.quantity * order_items.price) as revenue'), DB::raw('COUNT(DISTINCT orders.id) as orders'))
            ->groupBy('products.seller_id')
            ->orderByDesc('revenue')
            ->take(5)
            ->get();
        $sellerNames = User::whereIn('id', $topSellers->pluck('seller_id'))->pluck('name', 'id');
        $topSellers->each(fn (OrderItem $row) => $row->setAttribute('name', $sellerNames[$row->getAttribute('seller_id')] ?? 'Unknown seller'));

        $brandSales = $this->brandSales($salesLines);

        // First-party shopping funnel (see FunnelService): visitors per step and product conversion
        $funnel = ['7' => \App\Services\FunnelService::funnel(7), '30' => \App\Services\FunnelService::funnel(30)];
        $funnelProducts = \App\Services\FunnelService::topProducts(30);

        $suggestions = app(\App\Services\SuggestionService::class)->report(30);

        return view('admin.analytics.index', compact('stats', 'months', 'ordersByStatus', 'topProducts', 'topSellers', 'funnel', 'funnelProducts', 'brandSales', 'suggestions'));
    }

    /**
     * Top brands for the analytics page: units and revenue per brand over the last 30 days, from
     * the same order lines (and so the same idea of a sale) as the top products and sellers. One
     * grouped query on products.brand_id; products in the bin still count, and products without a
     * brand come out of it as the unbranded row. Share is of all branded revenue in the window.
     *
     * @param  Builder<OrderItem>  $salesLines
     * @return array{rows: Collection<int, array{brand: ?Brand, units: int, revenue: float, share: float}>, unbranded: ?array{units: int, revenue: float}, brandRevenue: float}
     */
    protected function brandSales(Builder $salesLines, int $limit = 10): array
    {
        $groups = (clone $salesLines)
            ->where('orders.created_at', '>=', now()->subDays(30))
            ->toBase()
            ->select('products.brand_id', DB::raw('SUM(order_items.quantity) as units'), DB::raw('SUM(order_items.quantity * order_items.price) as revenue'))
            ->groupBy('products.brand_id')
            ->orderByDesc('revenue')
            ->get();

        $unbranded = $groups->first(fn (stdClass $group) => $group->brand_id === null);
        $branded = $groups->filter(fn (stdClass $group) => $group->brand_id !== null);
        $brandRevenue = (float) $branded->sum('revenue');
        $top = $branded->take($limit);
        $brands = Brand::query()->withActiveProductCount()->whereIn('id', $top->pluck('brand_id'))->get()->keyBy('id');

        return [
            'rows' => $top->map(fn (stdClass $group) => [
                'brand' => $brands->get($group->brand_id),
                'units' => (int) $group->units,
                'revenue' => (float) $group->revenue,
                'share' => $brandRevenue > 0 ? (float) $group->revenue / $brandRevenue * 100 : 0.0,
            ])->values(),
            'unbranded' => $unbranded ? ['units' => (int) $unbranded->units, 'revenue' => (float) $unbranded->revenue] : null,
            'brandRevenue' => $brandRevenue,
        ];
    }

    public function settings()
    {
        $this->checkAdminRole();

        $settings = collect(Setting::DEFAULTS)->mapWithKeys(fn ($default, $key) => [$key => Setting::get($key)]);

        return view('admin.settings.index', compact('settings'));
    }

    public function updateSettings(Request $request)
    {
        $this->checkAdminRole();

        $validated = $request->validate([
            'announcement_text' => 'nullable|string|max:255',
            'contact_email' => 'nullable|email|max:255',
            'contact_phone' => ['nullable', 'string', 'max:30', 'regex:/^\+\d[\d ]{6,20}$/'],
            'company_legal_name' => 'sometimes|nullable|string|max:150',
            'company_trading_name' => 'sometimes|nullable|string|max:100',
            'company_registration_no' => 'sometimes|nullable|string|max:50',
            'company_address' => 'sometimes|nullable|string|max:300',
            'company_postal_address' => 'sometimes|nullable|string|max:300',
            'customer_service_hours' => 'sometimes|nullable|string|max:120',
            'return_window_days' => 'sometimes|required|integer|min:0|max:90',
            'whatsapp_number' => ['sometimes', 'nullable', 'string', 'max:20', 'regex:/^\+?[0-9 ]{7,20}$/'],
            'loyalty_spend_per_point' => 'required|numeric|min:1|max:100000',
            'referral_referrer_points' => 'required|integer|min:0|max:100000',
            'referral_referee_points' => 'required|integer|min:0|max:100000',
            'loyalty_tiers_enabled' => 'sometimes|boolean',
            'loyalty_tier_lagoon_min' => 'sometimes|required|numeric|min:1|max:100000000',
            'loyalty_tier_lagoon_multiplier' => 'sometimes|required|numeric|min:1|max:5',
            'loyalty_tier_atoll_min' => 'sometimes|required|numeric|min:1|max:100000000|gt:loyalty_tier_lagoon_min',
            'loyalty_tier_atoll_multiplier' => 'sometimes|required|numeric|min:1|max:5',
            'birthday_offer_enabled' => 'sometimes|boolean',
            'birthday_offer_percent' => 'sometimes|required|numeric|min:1|max:100',
            'birthday_offer_days' => 'sometimes|required|integer|min:1|max:60',
            'delivery_fee_greater_male' => 'sometimes|required|numeric|min:0|max:100000',
            'delivery_fee_islands' => 'sometimes|required|numeric|min:0|max:100000',
            'free_delivery_over' => 'sometimes|required|numeric|min:0|max:1000000',
            'default_commission_rate' => 'sometimes|required|numeric|min:0|max:100',
            // iruali's own shop (App\Support\OwnShop): an approved shop, or none
            'own_shop_id' => ['sometimes', 'nullable', 'integer', \Illuminate\Validation\Rule::exists('users', 'id')->where('is_seller', true)->where('seller_approved', true)],
            'payout_schedule' => 'sometimes|required|in:weekly,fortnightly,monthly',
            'payout_day' => 'sometimes|nullable|string|max:30',
            'late_shipment_days' => 'sometimes|required|integer|min:0|max:60',
            'late_start_hours' => 'sometimes|required|integer|min:1|max:720',
            'refund_approval_over' => 'sometimes|nullable|numeric|min:0|max:10000000',
            'prayer_times_enabled' => 'sometimes|boolean',
            'dhivehi_enabled' => 'sometimes|boolean',
            'staff_require_two_factor' => 'sometimes|boolean',
            'payment_card_enabled' => 'sometimes|boolean',
            'payment_transfer_enabled' => 'sometimes|boolean',
            'transfer_bank_name' => 'sometimes|nullable|string|max:100',
            'transfer_account_name' => 'sometimes|nullable|string|max:150',
            'transfer_account_number' => ['sometimes', 'nullable', 'string', 'max:40', \Illuminate\Validation\Rule::requiredIf($request->boolean('payment_transfer_enabled'))],
            'transfer_note' => 'sometimes|nullable|string|max:300',
            'transfer_qr_payload' => ['sometimes', 'nullable', 'string', 'max:600', function (string $attribute, mixed $value, \Closure $fail) {
                if (filled($value) && ! \App\Support\PayMvQr::valid(trim((string) $value))) {
                    $fail('This is not the text of a PayMV QR code. Paste it exactly as given, with nothing added or left out.');
                }
            }],
            'transfer_pay_within_hours' => 'sometimes|required|integer|min:1|max:168',
            'payment_cod_enabled' => 'sometimes|boolean',
            'cod_max_amount' => 'sometimes|required|numeric|min:0|max:1000000',
            'cod_greater_male_only' => 'sometimes|boolean',
            'analytics_provider' => 'sometimes|required|in:none,plausible,ga4',
            'analytics_id' => ['sometimes', 'nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/'],
            'analytics_domain' => ['sometimes', 'nullable', 'string', 'max:120', 'regex:/^[a-z0-9.-]+$/i'],
            'social_facebook' => 'sometimes|nullable|url|max:255',
            'social_instagram' => 'sometimes|nullable|url|max:255',
            'social_tiktok' => 'sometimes|nullable|url|max:255',
            'social_x' => 'sometimes|nullable|url|max:255',
            'abandoned_cart_emails_enabled' => 'sometimes|boolean',
            'abandoned_cart_sms_enabled' => 'sometimes|boolean',
            'abandoned_cart_voucher_percent' => 'sometimes|required|numeric|min:0|max:100',
            'points_expire_months' => 'sometimes|required|integer|min:0|max:120',
            'min_order_amount' => 'sometimes|nullable|numeric|min:0|max:1000000',
            'small_order_fee' => 'sometimes|nullable|numeric|min:0|max:100000',
            'small_order_threshold' => 'sometimes|nullable|numeric|min:0|max:1000000',
            'ordering_pause_mode' => 'sometimes|required|in:'.implode(',', \App\Support\OrderRules::PAUSE_MODES),
            'ordering_pause_from' => 'sometimes|nullable|date',
            'ordering_pause_until' => 'sometimes|nullable|date|after:ordering_pause_from',
            'ordering_pause_message' => 'sometimes|nullable|string|max:255',
            // "Import from a link": the MVR price suggested to shops (ProductImportService)
            'import_exchange_rates' => ['sometimes', 'nullable', 'string', 'max:1000', 'regex:/^(\s*[A-Za-z]{3}\s*[=:\s]\s*[0-9]+(\.[0-9]+)?\s*(\R|$))*\s*$/'],
            'import_shipping_per_kg' => 'sometimes|nullable|numeric|min:0|max:100000',
            'import_margin_percent' => 'sometimes|nullable|numeric|min:0|max:500',
            'preorder_confirm_days' => 'sometimes|required|integer|min:1|max:60',
        ], [
            'import_exchange_rates.regex' => 'Write one rate per line, like "USD 15.42".',
        ]);
        foreach (['import_exchange_rates'] as $key) {
            if (array_key_exists($key, $validated)) {
                $validated[$key] = trim((string) $validated[$key]);
            }
        }
        foreach (['import_shipping_per_kg', 'import_margin_percent'] as $key) {
            if (array_key_exists($key, $validated)) {
                $validated[$key] = (float) ($validated[$key] ?? 0);
            }
        }
        if (array_key_exists('preorder_confirm_days', $validated)) {
            $validated['preorder_confirm_days'] = (int) $validated['preorder_confirm_days'];
        }
        foreach (['min_order_amount', 'small_order_fee', 'small_order_threshold', 'refund_approval_over'] as $key) {
            if (array_key_exists($key, $validated)) {
                $validated[$key] = (float) ($validated[$key] ?? 0);
            }
        }
        if (($validated['ordering_pause_mode'] ?? null) !== null && $validated['ordering_pause_mode'] !== Setting::get('ordering_pause_mode', 'off')) {
            \App\Support\Audit::record('settings.ordering_pause', null, ['mode' => $validated['ordering_pause_mode']]);
        }

        $dhivehiBefore = \App\Services\LocalizationService::dhivehiEnabled();
        $twoFactorBefore = filter_var(Setting::get('staff_require_two_factor', 1), FILTER_VALIDATE_BOOLEAN);
        $ownShopBefore = (int) Setting::get('own_shop_id');
        Setting::set($validated);
        \App\Support\Audit::record('settings.saved', null, ['keys' => array_keys($validated)]);
        if (array_key_exists('own_shop_id', $validated) && (int) $validated['own_shop_id'] !== $ownShopBefore) {
            \App\Support\OwnShop::flush();
            \App\Support\Audit::record('settings.own_shop', null, ['from' => $ownShopBefore ?: null, 'to' => (int) $validated['own_shop_id'] ?: null]);
            // Gift cards are sold by iruali's own shop
            if ($shop = \App\Support\OwnShop::get()) {
                \App\Models\Product::withTrashed()->where('slug', 'gift-card')->update(['seller_id' => $shop->id]);
            }
        }
        if (array_key_exists('dhivehi_enabled', $validated) && (bool) $validated['dhivehi_enabled'] !== $dhivehiBefore) {
            \App\Support\Audit::record('settings.dhivehi', null, ['enabled' => (bool) $validated['dhivehi_enabled']]);
            \Illuminate\Support\Facades\Cache::forget('sitemap.xml'); // the Dhivehi pages come off (or back on) the sitemap
        }

        if (array_key_exists('staff_require_two_factor', $validated) && (bool) $validated['staff_require_two_factor'] !== $twoFactorBefore) {
            \App\Support\Audit::record('settings.staff_two_factor', null, ['required' => (bool) $validated['staff_require_two_factor']]);
        }

        return redirect()->route('admin.settings')->with('success', 'Settings saved.');
    }

    /**
     * Ask BML for the latest state of each card payment attempt on the order.
     */
    public function syncBmlPayment(Order $order, \App\Services\PaymentService $payments)
    {
        $this->checkAdminRole();

        $checked = 0;
        // Only card payments: the wallet's own row (transaction_id wallet-…) is not BML's to check
        foreach ($order->paymentTransactions()->where('gateway', 'bml')->whereNotNull('transaction_id')->get() as $transaction) {
            try {
                $payments->syncBml($transaction);
                $checked++;
            } catch (\Throwable $e) {
                report($e);

                return back()->with('error', 'Could not reach BML: '.$e->getMessage());
            }
        }

        return back()->with('success', $order->fresh()->payment_status === 'paid' ? 'BML confirms this order is paid.' : "Checked {$checked} payment attempt(s) with BML; none is confirmed.");
    }

    public function showOrder(Order $order, OrderService $orderService)
    {
        $this->checkAdminRole();

        $order->load(['user', 'items.product.seller', 'sellerOrders.seller', 'sellerOrders.conversation.messages.sender', 'sellerOrders.conversation.customer']);
        $nextStatuses = $orderService->nextStatuses($order);

        // Opening the order counts as reading its threads
        $messaging = app(\App\Services\MessagingService::class);
        $order->sellerOrders->each(fn ($part) => $part->conversation && $messaging->markRead($part->conversation, 'admin'));

        return view('admin.orders.show', compact('order', 'nextStatuses'));
    }

    public function updateOrderStatus(Request $request, Order $order, OrderService $orderService)
    {
        $this->checkAdminRole();

        $request->validate(['status' => 'required|in:'.implode(',', array_keys(OrderService::TRANSITIONS)), 'keep_booking_fee' => 'nullable|boolean']);

        // A pre-order's booking fee is refunded with the rest unless the admin keeps it (e.g. the balance was never paid)
        $keep = $request->status === 'cancelled' && $request->boolean('keep_booking_fee') && app(\App\Services\BookingFeeService::class)->keepable($order);
        if (! $orderService->updateOrderStatus($order, $request->status, $keep)) {
            return back()->with('error', "An order that is {$order->status} can't be moved to {$request->status}.");
        }

        return back()->with('success', 'Order marked as '.$request->status.'.'.($keep ? ' The booking fee of '.\App\Support\Money::format($order->deposit_amount).' is kept and credited to the shop (less commission).' : ''));
    }

    /**
     * Move one shop's part of an order (e.g. when the shop asked iruali to update it).
     */
    public function updatePartStatus(Request $request, Order $order, \App\Models\SellerOrder $part, \App\Services\FulfilmentService $fulfilment)
    {
        $this->checkAdminRole();
        abort_unless($part->order_id === $order->id, 404);

        $data = $request->validate([
            'status' => 'required|in:processing,shipped,out_for_delivery,delivered',
            'tracking_note' => 'nullable|string|max:255',
        ] + \App\Http\Controllers\TrackingController::rules());

        if (! $fulfilment->advance($part, $data['status'], $data['tracking_note'] ?? null, $data)) {
            return back()->with('error', "That part is {$part->status}; it can't be moved to {$request->status}.");
        }

        return back()->with('success', $part->shopName().' part marked as '.str_replace('_', ' ', $request->status).'.');
    }

    /**
     * Cancel one shop's part: it can't supply, and another shop has already sent its part.
     */
    public function cancelPart(Request $request, Order $order, \App\Models\SellerOrder $part, \App\Services\FulfilmentService $fulfilment)
    {
        $this->checkAdminRole();
        abort_unless($part->order_id === $order->id, 404);

        if ($problem = $fulfilment->cancelPart($part, $request->user())) {
            return back()->with('error', $problem);
        }

        return back()->with('success', $part->shopName().' part cancelled. Its items are back on sale, the shop and the customer are told'
            .((float) $part->fresh()->cancelled_refund > 0 ? ', and a refund of '.\App\Support\Money::format($part->fresh()->cancelled_refund).' is due.' : '.'));
    }

    public function recordRefund(Request $request, Order $order, PaymentService $payments)
    {
        $this->checkAdminRole();
        $data = $request->validate(['refund_reference' => 'required|string|max:100', 'refund_amount_seen' => 'nullable|numeric|min:0']);
        if ($problem = \App\Support\RefundApproval::problem($order, $request->user())) {
            return back()->with('error', $problem);
        }

        $seen = isset($data['refund_amount_seen']) ? (float) $data['refund_amount_seen'] : null;
        if (! $payments->markRefunded($order, $data['refund_reference'], $seen)) {
            return back()->with('error', self::refundChanged($order->fresh(), $seen) ?? 'No refund is due on this order.');
        }

        return back()->with('success', 'Refund recorded. The customer has been emailed.');
    }

    /**
     * Why recording a refund did nothing when the amount due changed since the page was opened.
     */
    public static function refundChanged(Order $order, ?float $seen): ?string
    {
        if ($seen === null || $order->refund_status !== 'due' || abs((float) $order->refund_amount - $seen) < 0.005) {
            return null;
        }

        return 'Nothing was recorded: the refund due changed from '.\App\Support\Money::format($seen).' to '.\App\Support\Money::format($order->refund_amount)
            .' since you opened the page (another refund was added). Send the difference, then record it again.';
    }

    public function approveRefund(Request $request, Order $order)
    {
        $this->checkAdminRole();
        if ($order->refund_status !== 'due' || ! \App\Support\RefundApproval::needed($order)) {
            return back()->with('error', 'This refund does not need an approval.');
        }
        \App\Support\RefundApproval::approve($order, $request->user());

        return back()->with('success', 'Refund approved. Another staff member can now send and record it.');
    }

    public function updatePayment(Request $request, Order $order, PaymentService $payments)
    {
        $this->checkAdminRole();

        $request->validate(['action' => 'required|in:confirm']);

        // Card orders are confirmed by BML; this is for older cash on delivery / bank transfer orders.
        // A booking-fee pre-order whose fee is paid can be marked paid only once its balance is asked for,
        // and a pre-order paid once the shop confirms only once it is confirmed.
        if ($order->payment_method === 'bml' || $order->status === 'cancelled' || $order->payment_status === 'paid' || ($order->payment_status === 'deposit_paid' && ! $order->balanceDue()) || $order->awaitingConfirmation()) {
            return back()->with('error', 'Card payments are confirmed by BML, and cancelled or already-paid orders (or a pre-order balance not asked for yet, or a pre-order the shop has not confirmed) can\'t be marked paid.');
        }

        $payments->confirm($order);

        return back()->with('success', 'Payment confirmed.');
    }
}
