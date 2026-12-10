<?php

namespace App\Business\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Money moved between two money accounts, or put in (owner_in) or taken out (owner_out) by the owner. */
class Transfer extends BusinessModel
{
    public const KINDS = ['transfer', 'owner_in', 'owner_out'];

    /** The owner's own money in and out: only the owner records or undoes these (part 11). */
    public const OWNERS = ['owner_in', 'owner_out'];

    protected $table = 'biz_transfers';

    protected $fillable = ['kind', 'from_account_id', 'to_account_id', 'date', 'note', 'created_by'];

    protected $casts = ['date' => 'date', 'amount' => 'decimal:2', 'voided_at' => 'datetime'];

    /** @return BelongsTo<Account, $this> */
    public function from(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'from_account_id');
    }

    /** @return BelongsTo<Account, $this> */
    public function to(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'to_account_id');
    }
}
