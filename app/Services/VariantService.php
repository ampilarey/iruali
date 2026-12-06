<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Traits\SecureFileUpload;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Keeps a product's variants in step with the rows a shop submitted on the product form.
 */
class VariantService
{
    use SecureFileUpload;

    /**
     * @param  array<int, array>  $rows  validated variants[] rows (see Seller\ProductRequest); "image" is an
     *                                   upload or the path of a file already stored
     */
    public function sync(Product $product, array $rows): void
    {
        DB::transaction(function () use ($product, $rows) {
            $existing = $product->variants()->get()->keyBy('id');
            $kept = [];

            foreach (array_values($rows) as $index => $row) {
                $id = (int) ($row['id'] ?? 0);
                $variant = $id ? $existing->get($id) : null;

                if (! empty($row['remove'])) {
                    continue; // handled as a removal below
                }

                $attributes = $this->cleanAttributes(json_decode((string) $row['attributes'], true) ?: []);
                $data = [
                    'attributes' => $attributes,
                    'type' => implode('/', array_keys($attributes)),
                    'name' => ['en' => implode(' / ', array_values($attributes))],
                    'sku' => trim((string) $row['sku']),
                    'price' => isset($row['price']) && $row['price'] !== '' ? round((float) $row['price'], 2) : null,
                    'price_adjustment' => 0,
                    // With one shared stock the option's own number is worked out from it (Product::syncVariantsFromSharedStock)
                    'stock_quantity' => (int) ($row['stock_quantity'] ?? ($variant ? $variant->stock_quantity : 0)),
                    'units' => $product->sharesStock() ? max(1, (int) ($row['units'] ?? 1)) : null,
                    // The shopper types the amount, in steps of the units: only for a stock counted by weight or volume
                    'typed_amount' => $typed = $product->sharesStock() && $product->stock_unit !== 'piece' && ! empty($row['typed_amount']),
                    // The fewest steps sold: given as such (an approved edit), or as the smallest amount the form typed
                    // The fewest sold. A typed option's form gives it as the smallest amount; otherwise it is a number of the option
                    'min_quantity' => $typed
                        ? max(1, filled($row['smallest'] ?? null) ? (int) ceil((int) $row['smallest'] / max(1, (int) ($row['units'] ?? 1))) : (int) ($row['min_quantity'] ?? 1))
                        : ((int) ($row['min_quantity'] ?? 0) > 1 ? (int) $row['min_quantity'] : null),
                    'wholesale' => ! empty($row['wholesale']),
                    'price_tiers' => ($tiers = $typed ? [] : \App\Support\QuantityPrices::clean($row['price_tiers'] ?? [])) !== [] ? $tiers : null,
                    'low_stock_threshold' => isset($row['low_stock_threshold']) && $row['low_stock_threshold'] !== '' ? (int) $row['low_stock_threshold'] : null,
                    'is_active' => ! empty($row['is_active']),
                    'sort_order' => $index,
                ];

                if ($variant) {
                    $variant->fill($data);
                } else {
                    $variant = new ProductVariant($data);
                    $variant->product_id = $product->id;
                }

                // A new upload, or (an approved edit, ProductReviewService) a file already stored for it
                $image = $row['image'] ?? null;
                $path = null;
                if ($image instanceof UploadedFile) {
                    $path = $this->storeFileSecurely($image, 'products/variants');
                } elseif (is_string($image) && $image !== '' && $image !== $variant->image) {
                    $path = $image;
                }
                if ($path) {
                    if ($variant->image) {
                        $this->deleteFile($variant->image);
                    }
                    $variant->image = $path;
                }

                $variant->save();
                $kept[$variant->id] = true;
            }

            // Rows the shop removed: keep the ones that were ever ordered (deactivated), drop the rest
            foreach ($existing as $variant) {
                if (! isset($kept[$variant->id])) {
                    $this->remove($variant);
                }
            }

            $product->refresh()->syncStockFromVariants();
            $product->syncWholesale();
        });
    }

    /**
     * Deactivate when there is order history (orders keep their line), delete otherwise.
     */
    public function remove(ProductVariant $variant): void
    {
        if ($variant->hasOrderHistory()) {
            $variant->update(['is_active' => false]);
        } else {
            if ($variant->image) {
                $this->deleteFile($variant->image);
            }
            $variant->delete();
        }
    }

    /**
     * Trim option names and values, drop blanks.
     */
    public function cleanAttributes(array $attributes): array
    {
        $clean = [];
        foreach ($attributes as $key => $value) {
            $key = trim((string) $key);
            $value = is_scalar($value) ? trim((string) $value) : '';
            if ($key !== '' && $value !== '') {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }

    /**
     * The option types and their values across a product's variants, e.g. ['Size' => ['S','M'], 'Colour' => ['Blue']].
     *
     * @return array<string, array<int, string>>
     */
    public function optionsOf(iterable $variants): array
    {
        $options = [];
        foreach ($variants as $variant) {
            foreach ($variant->attributes_list as $key => $value) {
                $options[$key] ??= [];
                if (! in_array($value, $options[$key], true)) {
                    $options[$key][] = $value;
                }
            }
        }

        return $options;
    }
}
