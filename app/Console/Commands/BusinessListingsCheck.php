<?php

namespace App\Console\Commands;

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
 * nightly. A difference is reported (Admin → Errors), never silently fixed.
 */
class BusinessListingsCheck extends Command
{
    protected $signature = 'business:listings-check';

    protected $description = 'Compare every listing linked to a Business tools stock item with the item';

    public function handle(): int
    {
        $differences = 0;
        foreach (User::query()->whereIn('id', DB::table('biz_item_listings')->select('shop_id'))->orderBy('id')->get() as $shop) {
            $lines = BusinessContext::for($shop, function () {
                $out = [];
                foreach (ItemListing::query()->with('item')->get() as $listing) {
                    $shown = $listing->product_variant_id !== null
                        ? ProductVariant::query()->whereKey($listing->product_variant_id)->value('stock_quantity')
                        : Product::query()->whereKey($listing->product_id)->value('stock_quantity');
                    $fits = SyncListingStock::fits($listing);
                    if ((int) $shown !== $fits) {
                        $out[] = "listing {$listing->product_id}".($listing->product_variant_id ? "/{$listing->product_variant_id}" : '')." shows {$shown}, item {$listing->item_id} allows {$fits}";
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
