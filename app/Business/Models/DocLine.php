<?php

namespace App\Business\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A line of a purchase or invoice: an item (or plain words), how much, at what price. */
class DocLine extends BusinessModel
{
    public $timestamps = false;

    protected $table = 'biz_doc_lines';

    protected $fillable = ['doc_id', 'item_id', 'description', 'quantity', 'unit', 'unit_price', 'gst_rate', 'line_total', 'gst', 'cost', 'stock_move_id', 'sort'];

    protected $casts = ['quantity' => 'decimal:3', 'unit_price' => 'decimal:2', 'gst_rate' => 'decimal:2', 'line_total' => 'decimal:2', 'gst' => 'decimal:2', 'cost' => 'decimal:2'];

    /** @return BelongsTo<Item, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }
}
