<?php

namespace App\Business\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

/** A processing batch: items in, items out, waste (ProcessingService). */
class Batch extends BusinessModel
{
    protected $table = 'biz_batches';

    protected $fillable = ['date', 'location_id', 'method', 'note', 'created_by'];

    protected $casts = ['date' => 'date', 'voided_at' => 'datetime'];

    /** @return HasMany<BatchLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(BatchLine::class)->orderBy('id');
    }
}
