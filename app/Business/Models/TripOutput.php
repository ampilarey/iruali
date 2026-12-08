<?php

namespace App\Business\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What came back from a trip: into the shop's own stock at this trip's price, or sold to a person. */
class TripOutput extends BusinessModel
{
    protected $table = 'biz_trip_outputs';

    protected $fillable = ['trip_id', 'item_id', 'description', 'quantity', 'price', 'total', 'destination', 'party_id'];

    protected $casts = ['quantity' => 'decimal:3', 'price' => 'decimal:2', 'total' => 'decimal:2'];

    /** @return BelongsTo<Item, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /** @return BelongsTo<Party, $this> */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }
}
