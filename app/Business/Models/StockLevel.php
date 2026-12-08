<?php

namespace App\Business\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** How much of an item is at one location: the sum of its moves there (StockLedger keeps it). */
class StockLevel extends BusinessModel
{
    protected $table = 'biz_stock_levels';

    protected $fillable = ['item_id', 'location_id'];

    protected $casts = ['quantity' => 'decimal:3'];

    /** @return BelongsTo<Item, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /** @return BelongsTo<Location, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }
}
