<?php

namespace App\Business\Jobs;

use App\Business\Models\ItemListing;
use App\Business\Support\BusinessContext;
use App\Business\Support\Num;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\StockEdits;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Business tools is the master for a linked listing (part 10): after any stock move of the item, each
 * of its listings is set to the whole number of listing units the item's stock allows, through the
 * stock page's own rules (StockEdits: units arriving for waiting pre-orders go to them first).
 */
class SyncListingStock implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function __construct(public int $shopId, public int $itemId) {}

    public function handle(StockEdits $edits): void
    {
        $shop = User::query()->find($this->shopId);
        if ($shop === null || ! \App\Business\Billing\BusinessAccess::on($shop, 'stock')) {
            return; // read-only or off: the listing is the shop's to set (StockEdits::linked())
        }
        $targets = BusinessContext::for($shop, fn () => ItemListing::query()->with('item')->where('item_id', $this->itemId)->get()
            ->map(fn (ItemListing $l) => [$l, self::fits($l)])->all());
        foreach ($targets as [$listing, $fits]) {
            if ($listing->product_variant_id !== null) {
                $variant = ProductVariant::query()->whereKey($listing->product_variant_id)->where('product_id', $listing->product_id)->first();
                if ($variant !== null && (int) $variant->stock_quantity !== $fits) {
                    $edits->apply([], [$variant->id => $fits], ['variants' => [$variant->id => (int) $variant->stock_quantity]], 'business');
                }
            } elseif (($product = Product::query()->whereKey($listing->product_id)->where('seller_id', $this->shopId)->first()) !== null && (int) $product->stock_quantity !== $fits) {
                $edits->apply([$product->id => $fits], [], ['products' => [$product->id => (int) $product->stock_quantity]], 'business');
            }
        }
    }

    /** The whole listing units the item's stock allows (never below zero). */
    public static function fits(ItemListing $listing): int
    {
        $per = Num::toInt((string) $listing->units, Num::QUANTITY);
        $level = Num::toInt((string) $listing->item?->stock_qty, Num::QUANTITY);

        return $per > 0 && $level > 0 ? intdiv($level, $per) : 0;
    }
}
