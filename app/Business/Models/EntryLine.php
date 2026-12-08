<?php

namespace App\Business\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One line of an entry: an account, a debit or a credit, and the person it is about when there is one. */
class EntryLine extends BusinessModel
{
    protected $table = 'biz_entry_lines';

    public $timestamps = false;

    protected $fillable = ['entry_id', 'account_id', 'party_id', 'debit', 'credit', 'memo'];

    protected $casts = ['debit' => 'decimal:2', 'credit' => 'decimal:2'];

    /** @return BelongsTo<Entry, $this> */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(Entry::class);
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** @return BelongsTo<Party, $this> */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }
}
