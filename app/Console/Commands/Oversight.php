<?php

namespace App\Console\Commands;

use App\Models\Dispute;
use App\Models\Order;
use App\Models\Product;
use App\Models\ReturnRequest;
use App\Models\SellerOrder;
use App\Models\User;
use App\Support\Money;
use App\Support\TeamAlerts;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Overseeing the shops, for iruali's management (team alerts; docs/TELEGRAM_PLAN.md step 1b):
 * each morning, shops with several paid orders cancelled in 7 days and products that were selling
 * and are now out of stock; with --summary, the day's figures with each shop's share.
 */
class Oversight extends Command
{
    protected $signature = 'iruali:oversight {--summary : Send the day\'s summary instead of the morning checks}';

    protected $description = 'Team alerts about the shops: many cancellations, popular products out of stock, the daily summary';

    public function handle(): int
    {
        if ($this->option('summary')) {
            TeamAlerts::send('daily_summary', $this->summary(), route('admin.analytics'));

            return self::SUCCESS;
        }

        $this->shopsThatCancel();
        $this->popularOutOfStock();

        return self::SUCCESS;
    }

    /** A shop told about once a week while it stays over the line. */
    protected function shopsThatCancel(): void
    {
        $limit = max(1, (int) config('telegram.shop_cancels', 3));
        $counts = SellerOrder::query()->where('seller_orders.status', 'cancelled')->where('seller_orders.updated_at', '>=', now()->subDays(7))
            ->whereNotNull('seller_orders.seller_id')
            ->whereHas('order', fn ($q) => $q->whereNotNull('paid_at'))
            ->groupBy('seller_orders.seller_id')->selectRaw('seller_orders.seller_id, COUNT(*) as cancelled')->toBase()->get();

        foreach ($counts as $row) {
            if ((int) $row->cancelled < $limit || ! Cache::add('oversight.shop_cancels.'.$row->seller_id, true, now()->addDays(7))) {
                continue;
            }
            $shop = User::find($row->seller_id);
            if ($shop && ! $shop->isSmokeTest()) {
                TeamAlerts::send('shop_cancels', 'iruali: '.$shop->shopName().' had '.$row->cancelled.' paid orders cancelled in the last 7 days.', route('admin.sellers.performance', $shop), \App\Services\Telegram\TeamDecisions::suspendButtons($shop));
            }
        }
    }

    /** One message listing the products; each product once a week. */
    protected function popularOutOfStock(): void
    {
        $units = max(1, (int) config('telegram.bestseller_units', 5));
        $sold = DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.paid_at', '>=', now()->subDays(30))->where('orders.status', '!=', 'cancelled')
            ->groupBy('order_items.product_id')->havingRaw('SUM(order_items.quantity) >= ?', [$units])
            ->selectRaw('order_items.product_id, SUM(order_items.quantity) as units')->pluck('units', 'product_id');

        $lines = [];
        foreach (Product::whereIn('id', $sold->keys())->where('is_active', true)->with(['seller', 'variants'])->get() as $product) {
            if ($product->effectiveStock() > 0 || ! Cache::add('oversight.bestseller_out.'.$product->id, true, now()->addDays(7))) {
                continue;
            }
            $lines[] = '• '.$product->getTranslation('name', 'en', false).' ('.($product->seller?->shopName() ?? 'no shop').'): '.(int) $sold[$product->id].' sold in 30 days';
        }
        if ($lines !== []) {
            TeamAlerts::send('bestseller_out', "iruali: out of stock and selling:\n".implode("\n", array_slice($lines, 0, 15)), route('admin.products'));
        }
    }

    /** Today (Maldives time): what was paid, cancelled, asked back and disputed, with each shop's share. */
    public function summary(?\Illuminate\Support\Carbon $since = null, ?string $label = null): string
    {
        $from = $since ?? now('Indian/Maldives')->startOfDay()->utc();
        $paid = Order::where('paid_at', '>=', $from)->where('status', '!=', 'cancelled');
        $lines = [
            $label ?? 'iruali today ('.now('Indian/Maldives')->format('j M').'):',
            'Paid orders: '.(clone $paid)->count().', '.Money::format((float) (clone $paid)->sum('total_amount')),
            'Cancelled: '.Order::where('status', 'cancelled')->where('updated_at', '>=', $from)->whereNotNull('placed_notified_at')->count(),
            'Returns asked: '.ReturnRequest::where('created_at', '>=', $from)->count().' · Disputes opened: '.Dispute::where('created_at', '>=', $from)->count(),
        ];

        $shops = SellerOrder::query()->join('orders', 'orders.id', '=', 'seller_orders.order_id')
            ->where('orders.paid_at', '>=', $from)->where('seller_orders.status', '!=', 'cancelled')->whereNotNull('seller_orders.seller_id')
            ->groupBy('seller_orders.seller_id')->selectRaw('seller_orders.seller_id, COUNT(*) as orders, SUM(seller_orders.subtotal) as sales')
            ->orderByDesc('sales')->limit(15)->toBase()->get();
        if ($shops->isNotEmpty()) {
            $names = User::whereIn('id', $shops->pluck('seller_id'))->get()->keyBy('id');
            $lines[] = 'By shop:';
            foreach ($shops as $row) {
                $lines[] = '• '.($names[$row->seller_id]?->shopName() ?? 'Shop '.$row->seller_id).': '.$row->orders.' '.((int) $row->orders === 1 ? 'order' : 'orders').', '.Money::format((float) $row->sales);
            }
        }

        return implode("\n", $lines);
    }
}
