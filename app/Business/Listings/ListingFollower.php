<?php

namespace App\Business\Listings;

use App\Business\Billing\BusinessAccess;
use App\Business\Jobs\FollowListingStock;
use App\Business\Models\ItemListing;
use App\Business\Support\BusinessContext;
use App\Models\Order;
use App\Models\OrderItem;
use Throwable;

/**
 * The marketplace side of linked listings (docs/BUSINESS_TOOLS_BUILD.md, part 10). Called by
 * OrderService, FulfilmentService and ReturnService after their own work is saved; it only queues
 * FollowListingStock, keyed by the order line, so a repeat changes nothing and nothing here can stop
 * or undo an order: any failure is reported and the order goes on.
 */
class ListingFollower
{
    /** An order took stock from its lines (a pre-order line takes none now). */
    public static function orderPlaced(Order $order): void
    {
        try {
            foreach ($order->items()->with('product')->get() as $item) {
                if (! $item->is_preorder && $item->stockedQuantity() > 0) {
                    self::queue($item, 'out', $item->stockedQuantity(), 'order-item:'.$item->id.':out');
                }
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Units of a line came back: a cancelled order or part ($key "cancel"), or a return ("return:{line id}"). */
    public static function putBack(OrderItem $item, int $quantity, string $key): void
    {
        try {
            if ($quantity > 0) {
                self::queue($item, 'back', $quantity, 'order-item:'.$item->id.':'.$key);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Stock that arrived went to a waiting pre-order line: the item follows for those units. */
    public static function preorderAllocated(OrderItem $item, int $quantity): void
    {
        try {
            if ($quantity > 0) {
                self::queue($item, 'out', $quantity, 'order-item:'.$item->id.':pre:'.(int) $item->preorder_allocated_quantity);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** A payout was paid: what iruali owed the shop for its online sales of linked listings is cleared. */
    public static function payoutPaid(\App\Models\SellerPayout $payout): void
    {
        try {
            $shop = $payout->seller;
            if ($shop !== null && BusinessAccess::on($shop, 'stock')
                && BusinessContext::for($shop, fn () => ItemListing::query()->exists())) {
                \App\Business\Jobs\ClearOnlineSales::dispatch((int) $payout->id)->afterCommit();
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    protected static function queue(OrderItem $item, string $direction, int $quantity, string $key): void
    {
        $shop = $item->product?->seller;
        if ($shop === null || ! BusinessAccess::on($shop, 'stock')) {
            return;
        }
        $linked = BusinessContext::for($shop, fn () => ItemListing::query()->where('product_id', $item->product_id)
            ->where(fn ($q) => $q->whereNull('product_variant_id')->orWhere('product_variant_id', $item->product_variant_id))->exists());
        if ($linked) {
            FollowListingStock::dispatch((int) $item->id, $direction, $quantity, $key)->afterCommit();
        }
    }
}
