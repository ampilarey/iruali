<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Facades\DB;

/**
 * Stock numbers a shop typed into a page (the stock page, the product form), saved so that nothing
 * that happened while the page was open is written over.
 *
 * The page sends each number as it was when the page opened (original) beside the one typed. Only
 * rows the shop changed are saved, and as the difference, under a row lock: a sale (or a cancelled
 * order's units coming back) while the page was open stays counted. More units for a product with
 * pre-orders waiting go to those orders first (PreorderService::receiveStock()). A row with no
 * original is saved as typed (an older page, or an API client that sends only the new number).
 */
class StockEdits
{
    public function __construct(protected PreorderService $preorders) {}

    /**
     * @param  array<int|string, int|string>  $products  product id => stock typed (products without variants)
     * @param  array<int|string, int|string>  $variants  variant id => stock typed
     * @param  array{products?: array<int|string, mixed>, variants?: array<int|string, mixed>}  $original  the same keys, as the page showed them
     * @return int rows changed
     */
    public function apply(array $products, array $variants, array $original, string $source): int
    {
        $changed = 0;
        $arrivals = []; // product id => [variant id, or 0 => units]
        // A listing linked to a Business tools stock item follows the item: only Business tools sets it (part 10)
        if ($source !== 'business') {
            [$products, $variants] = $this->withoutLinked($products, $variants);
        }
        DB::transaction(function () use ($products, $variants, $original, &$changed, &$arrivals) {
            foreach ($products as $id => $stock) {
                $locked = Product::whereKey((int) $id)->lockForUpdate()->first();
                // A product with variants has no stock of its own, unless its options share one (StockUnits)
                if (! $locked || ($locked->has_variants && ! $locked->sharesStock())) {
                    continue;
                }
                $delta = (int) $stock - $this->originalOf($original['products'] ?? [], $id, (int) $locked->stock_quantity);
                if ($delta === 0) {
                    continue;
                }
                if ($delta > 0 && $this->preorders->waitingUnits($locked->id) > 0) {
                    $arrivals[$locked->id][0] = $delta;
                } else {
                    $locked->update(['stock_quantity' => max(0, (int) $locked->stock_quantity + $delta)]);
                }
                $changed++;
            }
            foreach ($variants as $id => $stock) {
                $locked = ProductVariant::whereKey((int) $id)->lockForUpdate()->first();
                // An option sharing the product's stock has none to edit: its number is worked out
                if (! $locked || $locked->product?->sharesStock()) {
                    continue;
                }
                $delta = (int) $stock - $this->originalOf($original['variants'] ?? [], $id, (int) $locked->stock_quantity);
                if ($delta === 0) {
                    continue;
                }
                if ($delta > 0 && $this->preorders->waitingUnits((int) $locked->product_id) > 0) {
                    $arrivals[(int) $locked->product_id][(int) $locked->id] = $delta;
                } else {
                    $locked->update(['stock_quantity' => max(0, (int) $locked->stock_quantity + $delta)]);
                }
                $changed++;
            }
        });

        foreach ($arrivals as $productId => $units) {
            if ($product = Product::find($productId)) {
                $this->preorders->receiveStock($product, $units, $source);
            }
        }
        foreach (array_unique(array_merge(array_keys($arrivals), ProductVariant::whereIn('id', array_map('intval', array_keys($variants)))->pluck('product_id')->all())) as $productId) {
            Product::find($productId)?->syncStockFromVariants();
        }

        return $changed;
    }

    /**
     * The rows that are not linked to a Business tools stock item (biz_item_listings).
     *
     * @param  array<int|string, int|string>  $products
     * @param  array<int|string, int|string>  $variants
     * @return array{0: array<int|string, int|string>, 1: array<int|string, int|string>}
     */
    protected function withoutLinked(array $products, array $variants): array
    {
        $variantProducts = $variants === [] ? collect() : ProductVariant::whereIn('id', array_map('intval', array_keys($variants)))->pluck('product_id', 'id');

        return [
            array_filter($products, fn ($id) => ! self::linked((int) $id), ARRAY_FILTER_USE_KEY),
            array_filter($variants, fn ($id) => ! isset($variantProducts[(int) $id]) || ! self::linked((int) $variantProducts[(int) $id], (int) $id), ARRAY_FILTER_USE_KEY),
        ];
    }

    /**
     * Whether a product (without $variantId: the product's own stock) or one of its variants follows a
     * Business tools stock item, so that only Business tools sets it (part 10). Only while the shop's
     * stock feature is on: read-only or off, Business tools cannot act, and the listing is the shop's
     * to set again everywhere (stock page, product form, bulk edit, CSV, pre-orders, Telegram).
     */
    public static function linked(int $productId, ?int $variantId = null): bool
    {
        return self::followedItem($productId, $variantId) !== null;
    }

    /** The Business tools stock item (its id) a listing follows while the shop's stock feature is on; null otherwise. */
    public static function followedItem(int $productId, ?int $variantId = null): ?int
    {
        $row = DB::table('biz_item_listings')->where('product_id', $productId)
            ->where(fn ($q) => $q->whereNull('product_variant_id')->when($variantId, fn ($w) => $w->orWhere('product_variant_id', $variantId)))
            ->orderByRaw('product_variant_id IS NULL')->first(['item_id', 'shop_id']);

        return $row !== null && self::stockOn((int) $row->shop_id) ? (int) $row->item_id : null;
    }

    /**
     * Every listing of a shop that follows a stock item now (none while its stock feature is not on),
     * for pages that list many: "product id:variant id" (0 for the product's own stock) => item id.
     *
     * @return array<string, int>
     */
    public static function linkedItems(int $shopId): array
    {
        if (! self::stockOn($shopId)) {
            return [];
        }

        return DB::table('biz_item_listings')->where('shop_id', $shopId)->get(['item_id', 'product_id', 'product_variant_id'])
            ->mapWithKeys(fn ($row) => [$row->product_id.':'.($row->product_variant_id ?? 0) => (int) $row->item_id])->all();
    }

    protected static function stockOn(int $shopId): bool
    {
        return \App\Business\Billing\BusinessAccess::on(\App\Models\User::find($shopId), 'stock');
    }

    /**
     * The product form: save its stock numbers for the product and its existing variants as above,
     * then put today's numbers back into the form, so saving the rest of the form writes no stale
     * stock (ProductEditService::apply(), ProductReviewService::submitForm()).
     *
     * @param  array<string, mixed>  $form  ProductEditService::formFromRequest()
     * @param  array<string, mixed>  $original  the form's original[...] fields
     * @return array<string, mixed>
     */
    public function fromProductForm(Product $product, array $form, array $original, bool $apply = true): array
    {
        $products = [];
        $shares = $product->sharesStock() && ! empty($form['product']['shared_stock']) && ! empty($form['product']['has_variants']);
        $plain = ! $product->has_variants && empty($form['product']['has_variants']);
        if (($plain || $shares) && array_key_exists('stock_quantity', $form['product'])) {
            $products[$product->id] = (int) $form['product']['stock_quantity'];
        }
        $own = $product->variants()->pluck('id')->map(fn ($id) => (int) $id)->all();
        $variants = [];
        foreach ($form['variants'] as $row) {
            $id = (int) ($row['id'] ?? 0);
            // Options that shared one stock had no number of their own: what the form types now is saved as typed
            if ($id && in_array($id, $own, true) && empty($row['remove']) && array_key_exists('stock_quantity', $row) && ! $product->sharesStock()) {
                $variants[$id] = (int) $row['stock_quantity'];
            }
        }
        if ($products === [] && $variants === []) {
            return $form;
        }

        // $apply false: this form's stock change was already saved (the same form sent again); only
        // today's numbers go back into the form
        if ($apply) {
            $this->apply($products, $variants, $original, 'product_form');
        }

        if ($products !== []) {
            $form['product']['stock_quantity'] = (int) Product::whereKey($product->id)->value('stock_quantity');
        }
        $now = ProductVariant::whereIn('id', array_keys($variants))->pluck('stock_quantity', 'id');
        foreach ($form['variants'] as $i => $row) {
            $id = (int) ($row['id'] ?? 0);
            if (isset($variants[$id], $now[$id])) {
                $form['variants'][$i]['stock_quantity'] = (int) $now[$id];
            }
        }

        return $form;
    }

    /** @param  array<int|string, mixed>  $originals */
    protected function originalOf(array $originals, int|string $id, int $live): int
    {
        $value = $originals[$id] ?? null;

        return is_numeric($value) ? (int) $value : $live;
    }
}
