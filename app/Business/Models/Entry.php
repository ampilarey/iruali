<?php

namespace App\Business\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One entry in a shop's books: its lines' debits equal its credits (Books::post() refuses any other).
 * Never changed once made: undone by a reversing entry (Books::reverse()).
 */
class Entry extends BusinessModel
{
    protected $table = 'biz_entries';

    protected $fillable = ['date', 'description', 'source_type', 'source_id', 'reverses_id', 'reversed_by_id', 'created_by'];

    protected $casts = ['date' => 'date'];

    /** @return HasMany<EntryLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(EntryLine::class);
    }

    /** @return BelongsTo<Entry, $this> */
    public function reverses(): BelongsTo
    {
        return $this->belongsTo(Entry::class, 'reverses_id');
    }
}
