<?php

namespace App\Business\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What came back from a trip: into the shop's own stock at this trip's price, or sold to a person (an
 * invoice). Removed while the trip is open by voiding it (voided_at): its stock move and income are
 * reversed, or its invoice voided. Only a line that is not removed, and whose invoice is not void, counts.
 */
class TripOutput extends BusinessModel
{
    protected $table = 'biz_trip_outputs';

    protected $fillable = ['trip_id', 'item_id', 'description', 'quantity', 'price', 'total', 'destination', 'party_id'];

    protected $casts = ['quantity' => 'decimal:3', 'price' => 'decimal:2', 'total' => 'decimal:2', 'voided_at' => 'datetime'];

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

    /** @return BelongsTo<Doc, $this> */
    public function doc(): BelongsTo
    {
        return $this->belongsTo(Doc::class);
    }

    /**
     * The lines that count: not removed, and not sold on an invoice that is void.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeCounted(Builder $query): Builder
    {
        return $query->whereNull('voided_at')->whereDoesntHave('doc', fn (Builder $doc) => $doc->where('status', 'void'));
    }

    public function counts(): bool
    {
        return $this->voided_at === null && ($this->doc_id === null || $this->doc?->status !== 'void');
    }
}
