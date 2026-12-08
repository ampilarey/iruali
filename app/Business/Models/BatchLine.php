<?php

namespace App\Business\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A line of a batch: what went in, came out, or was wasted. */
class BatchLine extends BusinessModel
{
    public $timestamps = false;

    protected $table = 'biz_batch_lines';

    protected $fillable = ['batch_id', 'direction', 'item_id', 'description', 'quantity', 'share'];

    protected $casts = ['quantity' => 'decimal:3', 'share' => 'decimal:2', 'unit_cost' => 'decimal:4', 'value' => 'decimal:2'];

    /** @return BelongsTo<Item, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }
}
