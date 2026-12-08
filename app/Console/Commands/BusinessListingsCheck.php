<?php

namespace App\Console\Commands;

use App\Business\Billing\BusinessAccess;
use App\Business\Jobs\SyncListingStock;
use App\Business\Models\ItemListing;
use App\Business\Support\BusinessContext;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Business tools, part 10: every listing linked to a stock item compared with what the item allows,
 * nightly. A difference is reported (Admin → Errors), never silently fixed. Only while the shop's stock
 * feature is on (read-only or off, the listing is the shop's to set, so it is not compared; switched on
 * again, a listing that drifted meanwhile is reported). A deleted product is not on sale and is skipped.
 */
class BusinessListingsCheck extends Command
{
    protected $signature = 'business:listings-check';

    protected $description = 'Compare every listing linked to a Business tools stock item with the item';

    public function handle(): int
    {
        $differences = 0;
        foreach (User::query()->whereIn('id', DB::table('biz_item_listings')->select('shop_id'))->orderBy('id')->get() as $shop) {
            if (! BusinessAccess::on($shop, 'stock')) {
                continue;
            }
            $lines = BusinessContext::for($shop, function () {
                $out = [];
                foreach (ItemListing::query()->with('item')->get() as $listing) {
                    $product = Product::query()->find($listing->product_id); // a deleted product is not found
                    if ($product === null) {
                        continue;
                    }
                    $name = "listing {$listing->product_id}".($listing->product_variant_id ? "/{$listing->product_variant_id}" : '');
                    // A product linked as a whole whose options now keep their own stock: no number follows the item
                    if ($listing->product_variant_id === null && $product->has_variants && ! $product->sharesStock()) {
                        $out[] = "{$name} is linked as a whole but its options keep their own stock: link each option";

                        continue;
                    }
                    $shown = $listing->product_variant_id !== null
                        ? ProductVariant::query()->whereKey($listing->product_variant_id)->value('stock_quantity')
                        : $product->stock_quantity;
                    $fits = SyncListingStock::fits($listing);
                    if ((int) $shown !== $fits) {
                        $out[] = "{$name} shows {$shown}, item {$listing->item_id} allows {$fits}";
                    }
                }

                return $out;
            });
            if ($lines !== []) {
                $differences += count($lines);
                $this->error("Shop {$shop->id}: ".implode('; ', $lines));
                report(new RuntimeException("Business tools linked listings of shop {$shop->id} differ from their items: ".implode('; ', $lines)));
            }
        }
        $this->info("Differences: {$differences}.");

        return $differences === 0 ? self::SUCCESS : self::FAILURE;
    }
}
