<?php

namespace App\Business\Models;

use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A shop's listing (a product, or one of its variants) that follows one of its stock items (part 10). */
class ItemListing extends BusinessModel
{
    protected $table = 'biz_item_listings';

    protected $fillable = ['item_id', 'product_id', 'product_variant_id', 'units'];

    protected $casts = ['units' => 'decimal:3'];

    /** @return BelongsTo<Item, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return BelongsTo<ProductVariant, $this> */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }
}
