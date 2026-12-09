<?php

namespace App\Business\Listings;

use App\Business\Billing\BusinessAccess;
use App\Business\Billing\BusinessBilling;
use App\Business\Billing\ShopFeature;
use App\Business\Jobs\BookOnlineSale;
use App\Business\Jobs\ClearOnlineSales;
use App\Business\Jobs\FollowListingStock;
use App\Business\Models\ItemListing;
use App\Business\Models\Party;
use App\Business\Models\StockMove;
use App\Business\Support\BusinessContext;
use App\Events\OrderPaid;
use App\Events\OrderPlaced;
use App\Events\OrderStockPutBack;
use App\Events\PayoutPaid;
use App\Events\PreorderStockAllocated;
use App\Events\ShopClosed;
use App\Models\OrderItem;
use App\Models\SellerOrder;
use App\Models\SellerPayout;
use App\Models\User;
use Closure;
use Illuminate\Events\Dispatcher;
use Throwable;

/**
 * Business tools listening to the marketplace (docs/BUSINESS_TOOLS_BUILD.md → "The marketplace never
 * depends on Business tools", part 10). The marketplace only fires events (app/Events), heard once its
 * own transaction has committed; this decides whether the shop's Business tools care and queues the
 * work. Nothing here can stop or undo an order, a payment or a payout: every failure is reported and
 * the marketplace goes on.
 */
class ListingFollower
{
    /** @return array<class-string, string> */
    public function subscribe(Dispatcher $events): array
    {
        return [
            OrderPlaced::class => 'orderPlaced',
            OrderPaid::class => 'orderPaid',
            OrderStockPutBack::class => 'putBack',
            PreorderStockAllocated::class => 'preorderAllocated',
            PayoutPaid::class => 'payoutPaid',
            ShopClosed::class => 'shopClosed',
        ];
    }

    /** An order took stock from its lines (a pre-order line takes none now): the linked ones' items follow. */
    public function orderPlaced(OrderPlaced $event): void
    {
        $this->safely(function () use ($event) {
            foreach (OrderItem::query()->where('order_id', $event->orderId)->with('product.seller')->get() as $item) {
                $this->safely(function () use ($item) {
                    if (! $item->is_preorder && $item->stockedQuantity() > 0 && $this->linked($item)) {
                        FollowListingStock::dispatch((int) $item->id, 'out', $item->stockedQuantity(), 'order-item:'.$item->id.':out');
                    }
                });
            }
        });
    }

    /** Stock that arrived went to a waiting pre-order line: the item follows for those units. */
    public function preorderAllocated(PreorderStockAllocated $event): void
    {
        $this->safely(function () use ($event) {
            $item = OrderItem::query()->with('product.seller')->find($event->orderItemId);
            if ($item !== null && $event->quantity > 0 && $this->linked($item)) {
                FollowListingStock::dispatch((int) $item->id, 'out', $event->quantity, 'order-item:'.$item->id.':pre:'.$event->allocated);
            }
        });
    }

    /**
     * Units of a line came back (a cancel, a return): what went out for it comes back to its item, even
     * if the listing has been unlinked since (FollowListingStock finds the item from the line's moves).
     */
    public function putBack(OrderStockPutBack $event): void
    {
        $this->safely(function () use ($event) {
            $item = OrderItem::query()->with(['product' => fn ($q) => $q->withTrashed()->with('seller')])->find($event->orderItemId);
            $shop = $item?->product?->seller;
            if ($item === null || $shop === null || $event->quantity <= 0 || ! BusinessAccess::on($shop, 'stock')) {
                return;
            }
            if (BusinessContext::for($shop, fn () => StockMove::query()->where('source_type', 'order_item')->where('source_id', $item->id)->exists())) {
                FollowListingStock::dispatch((int) $item->id, 'back', $event->quantity, 'order-item:'.$item->id.':'.$event->key);
            }
        });
    }

    /** An order was paid: each shop part whose linked lines went out is booked as an online sale. */
    public function orderPaid(OrderPaid $event): void
    {
        $this->safely(function () use ($event) {
            foreach (SellerOrder::query()->where('order_id', $event->orderId)->whereNotNull('seller_id')->get() as $part) {
                $this->safely(function () use ($part) {
                    $shop = User::query()->find($part->seller_id);
                    if ($shop === null || (! \App\Support\OwnShop::is($shop) && ShopFeature::query()->where('shop_id', $shop->id)->doesntExist())) {
                        return; // a shop that never had Business tools
                    }
                    $lines = OrderItem::query()->where('order_id', $part->order_id)->pluck('id');
                    if (BusinessContext::for($shop, fn () => StockMove::query()->where('source_type', 'order_item')->whereIn('source_id', $lines)->exists())) {
                        BookOnlineSale::dispatch((int) $part->id);
                    }
                });
            }
        });
    }

    /**
     * A payout was paid: the Business tools fees it took are paid now, so a tool read-only for them is on
     * again at once (not at the nightly run); and what iruali owed the shop on its online sales is cleared,
     * whatever the listings are now.
     */
    public function payoutPaid(PayoutPaid $event): void
    {
        $this->safely(function () use ($event) {
            $shopId = SellerPayout::query()->whereKey($event->payoutId)->value('seller_id');
            if ($shopId !== null) {
                app(BusinessBilling::class)->settleFromPayouts((int) $shopId);
            }
        });
        $this->safely(function () use ($event) {
            $payout = SellerPayout::query()->with('seller')->find($event->payoutId);
            if ($payout?->seller !== null && BusinessContext::for($payout->seller, fn () => Party::query()->where('system_key', Party::ONLINE_SALES)->exists())) {
                ClearOnlineSales::dispatch((int) $payout->id);
            }
        });
    }

    /** A closed shop: every feature is switched off, its records stay downloadable for 90 days. */
    public function shopClosed(ShopClosed $event): void
    {
        $this->safely(function () use ($event) {
            if (($shop = User::withTrashed()->find($event->shopId)) !== null) {
                BusinessAccess::shopClosed($shop);
            }
        });
    }

    /** Whether the line's listing follows a stock item now (the shop's stock feature on, the listing linked). */
    protected function linked(OrderItem $item): bool
    {
        $shop = $item->product?->seller;
        if ($shop === null || ! BusinessAccess::on($shop, 'stock')) {
            return false;
        }

        return BusinessContext::for($shop, fn () => ItemListing::query()->where('product_id', $item->product_id)
            ->where(fn ($q) => $q->whereNull('product_variant_id')->orWhere('product_variant_id', $item->product_variant_id))->exists());
    }

    protected function safely(Closure $work): void
    {
        try {
            $work();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
