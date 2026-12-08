<?php

namespace App\Business\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One who took part in a trip: a worker, or the asset itself (no person), with share units. */
class TripMember extends BusinessModel
{
    protected $table = 'biz_trip_members';

    protected $fillable = ['trip_id', 'party_id', 'role', 'units'];

    protected $casts = ['units' => 'decimal:2', 'amount' => 'decimal:2'];

    /** @return BelongsTo<Party, $this> */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }
}
