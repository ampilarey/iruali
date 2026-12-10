<?php

namespace App\Business\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Something a shop buys, makes, keeps or sells, counted in its own unit (docs/BUSINESS_TOOLS_BUILD.md,
 * part 3). stock_qty and stock_value are kept by StockLedger alone (the sum of the item's moves);
 * avg_cost is stock_value ÷ stock_qty, the last one kept while the stock is at zero.
 */
class Item extends BusinessModel
{
    public const KINDS = ['goods', 'raw', 'supply'];

    protected $table = 'biz_items';

    // stock_qty, stock_value, avg_cost and low_alerted_at are written by StockLedger only (forceFill)
    protected $fillable = ['name', 'name_dv', 'code', 'unit', 'kind', 'tracks_stock', 'reorder_level', 'sale_price', 'gst_applies', 'archived'];

    protected $casts = [
        'tracks_stock' => 'boolean',
        'gst_applies' => 'boolean',
        'archived' => 'boolean',
        'stock_qty' => 'decimal:3',
        'stock_value' => 'decimal:2',
        'avg_cost' => 'decimal:4',
        'reorder_level' => 'decimal:3',
        'sale_price' => 'decimal:2',
        'low_alerted_at' => 'datetime',
    ];

    /** @return HasMany<StockMove, $this> */
    public function moves(): HasMany
    {
        return $this->hasMany(StockMove::class);
    }

    /** @return HasMany<StockLevel, $this> */
    public function levels(): HasMany
    {
        return $this->hasMany(StockLevel::class);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('archived', false);
    }

    /** The name in the reader's language when it has one. */
    public function label(): string
    {
        return app()->getLocale() === 'dv' && filled($this->name_dv) ? (string) $this->name_dv : (string) $this->name;
    }

    /** At or below its reorder level (an item without one is never low). */
    public function isLow(): bool
    {
        return $this->tracks_stock && $this->reorder_level !== null && (float) $this->stock_qty <= (float) $this->reorder_level;
    }
}
