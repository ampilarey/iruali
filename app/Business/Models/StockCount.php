<?php

namespace App\Business\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

/** A stock count: what is really there, entered item by item, its differences posted once (StockService). */
class StockCount extends BusinessModel
{
    protected $table = 'biz_stock_counts';

    protected $fillable = ['location_id', 'date', 'status', 'note', 'entry_id', 'created_by', 'posted_at'];

    protected $casts = ['date' => 'date', 'posted_at' => 'datetime'];

    /** @return HasMany<StockCountLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(StockCountLine::class);
    }
}
