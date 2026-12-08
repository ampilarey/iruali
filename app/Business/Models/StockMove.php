<?php

namespace App\Business\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One movement of stock in or out (StockLedger::move() only). Never changed: undone by an opposite move. */
class StockMove extends BusinessModel
{
    public const KINDS = ['opening', 'receipt', 'issue', 'adjust', 'waste', 'count', 'process_in', 'process_out', 'trip'];

    protected $table = 'biz_stock_moves';

    protected $fillable = ['item_id', 'location_id', 'date', 'kind', 'quantity', 'unit_cost', 'value', 'balance_after', 'reason', 'source_type', 'source_id', 'key', 'created_by'];

    protected $casts = ['date' => 'date', 'quantity' => 'decimal:3', 'unit_cost' => 'decimal:4', 'value' => 'decimal:2', 'balance_after' => 'decimal:3'];

    /** @return BelongsTo<Item, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }
}
