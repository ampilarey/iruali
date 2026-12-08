<?php

namespace App\Business\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One item in a stock count: what the books expected when it began, and what was counted. */
class StockCountLine extends BusinessModel
{
    protected $table = 'biz_stock_count_lines';

    public $timestamps = false;

    protected $fillable = ['stock_count_id', 'item_id', 'expected', 'counted'];

    protected $casts = ['expected' => 'decimal:3', 'counted' => 'decimal:3'];

    /** @return BelongsTo<Item, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }
}
