<?php

namespace App\Business\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An expense: paid from a money account, or owed (then a purchase to pay later). MoneyService posts it. */
class Expense extends BusinessModel
{
    protected $table = 'biz_expenses';

    protected $fillable = ['account_id', 'date', 'party_id', 'paid_from_id', 'trip_id', 'note', 'created_by'];

    protected $casts = ['date' => 'date', 'amount' => 'decimal:2', 'gst' => 'decimal:2', 'total' => 'decimal:2', 'voided_at' => 'datetime'];

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** @return BelongsTo<Account, $this> */
    public function paidFrom(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'paid_from_id');
    }

    /** @return BelongsTo<Party, $this> */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }
}
