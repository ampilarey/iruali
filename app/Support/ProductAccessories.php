<?php

namespace App\Support;

use App\Models\Product;

/**
 * "Goes well with" (docs/PRODUCT_PAGE_BUILD.md, Part 4): up to MAX of the shop's own other products shown
 * with a product. Only the shop's own products can be chosen, never another shop's (an id sent for one is
 * dropped), never the product itself.
 */
class ProductAccessories
{
    public const MAX = 8;

    /**
     * The ids a form or a payload asks for, kept only when they are the shop's own other products, in order.
     *
     * @return list<int>
     */
    public static function clean(mixed $ids, int $sellerId, ?int $productId): array
    {
        $wanted = [];
        foreach (is_array($ids) ? $ids : [] as $id) {
            if (is_numeric($id) && (int) $id > 0 && (int) $id !== $productId && ! in_array((int) $id, $wanted, true)) {
                $wanted[] = (int) $id;
            }
        }
        if ($wanted === []) {
            return [];
        }
        $own = Product::where('seller_id', $sellerId)->whereIn('id', $wanted)->whereNull('item_request_id')->pluck('id')->map(fn ($id) => (int) $id)->all();

        return array_slice(array_values(array_filter($wanted, fn ($id) => in_array($id, $own, true))), 0, self::MAX);
    }

    /**
     * The product's accessories as ids, in order.
     *
     * @return list<int>
     */
    public static function ids(Product $product): array
    {
        if (! $product->exists) {
            return [];
        }

        return $product->accessories()->pluck('products.id')->map(fn ($id) => (int) $id)->values()->all();
    }

    /** @param list<int> $ids */
    public static function sync(Product $product, array $ids): void
    {
        $rows = [];
        foreach (self::clean($ids, (int) $product->seller_id, (int) $product->id) as $i => $id) {
            $rows[$id] = ['sort_order' => $i];
        }
        $product->accessories()->sync($rows);
    }
}
