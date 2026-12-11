<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CartItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'cart_id',
        'product_id',
        'product_variant_id',
        'quantity',
        'price',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'quantity' => 'integer',
    ];

    /** @return BelongsTo<Cart, $this> */
    public function cart(): BelongsTo
    {
        return $this->belongsTo(Cart::class);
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

    /**
     * The line at today's price (unit_price), as the cart's totals and the order count it: the price
     * stored when it was added may have changed since (a deal ended, the shop changed it).
     */
    public function getSubtotalAttribute()
    {
        return round($this->quantity * $this->unit_price, 2);
    }

    /**
     * What one unit costs now: the variant's price when the line has one, else the product's.
     */
    public function getUnitPriceAttribute(): float
    {
        // A quoted line (bulk quote) keeps the price the shop quoted
        if ($this->quote_request_id !== null) {
            return round((float) $this->price, 2);
        }

        // The price at this line's quantity, when the shop set quantity prices (App\Support\QuantityPrices)
        if ($this->variant) {
            $price = $this->variant->setRelation('product', $this->product)->effectivePrice();

            return $this->variant->isTypedAmount() ? $price : \App\Support\QuantityPrices::priceFor($this->variant->price_tiers, (int) $this->quantity, $price);
        }

        return \App\Support\QuantityPrices::priceFor($this->product->wholesale_pricing ?? null, (int) $this->quantity, (float) ($this->product->final_price ?? 0));
    }

    /** A line whose amount the shopper typed (App\Support\StockUnits): its quantity counts steps of the option's units. */
    public function isTypedAmount(): bool
    {
        return $this->quote_request_id === null && $this->variant !== null && $this->variant->setRelation('product', $this->product)->isTypedAmount();
    }

    /** The amount of a typed line in the stock's unit (grams, millilitres): steps × the step. */
    public function typedAmount(): int
    {
        return (int) $this->quantity * max(1, (int) $this->variant?->units);
    }

    public function getFinalPriceAttribute()
    {
        return $this->unit_price;
    }

    /**
     * Units that can still be bought of this line (the variant's stock when it has one), or when it
     * is sold out and the shop takes pre-orders for it, the pre-order units still open.
     */
    public function availableStock(): int
    {
        if ($this->product_variant_id) {
            $stock = $this->variant && $this->variant->is_active ? (int) $this->variant->stock_quantity : 0;
        } else {
            $stock = (int) ($this->product->stock_quantity ?? 0);
        }

        // Sold out: the pre-order units still open, if the shop takes pre-orders (App\Services\PreorderService)
        if ($stock > 0 || ! $this->product || ($this->product_variant_id && ! $this->variant) || ($this->product->has_variants && ! $this->product_variant_id)) {
            return $stock;
        }

        return app(\App\Services\PreorderService::class)->unitsLeft($this->product, $this->variant);
    }

    /**
     * The variant as shown to the customer ("M / Blue"), or null for a plain product.
     */
    public function variantLabel(): ?string
    {
        return $this->variant?->displayName();
    }

    /**
     * The accepted bulk quote this line was made from: its quantity is locked and its price fixed
     * (QuoteService).
     *
     * @return BelongsTo<QuoteRequest, $this>
     */
    public function quoteRequest(): BelongsTo
    {
        return $this->belongsTo(QuoteRequest::class);
    }
}
