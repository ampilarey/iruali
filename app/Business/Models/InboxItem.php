<?php

namespace App\Business\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A bill or a payment another linked shop sent, for this shop to confirm or question (part 12).
 * Status: waiting, questioned (a thread opened; it can still be confirmed once settled), confirmed
 * (it made this shop's purchase or payment, result_id), or withdrawn (the sender voided it before it
 * was confirmed). One the sender voided after it was confirmed stays confirmed, with withdrawn_at set.
 */
class InboxItem extends BusinessModel
{
    /** The statuses that can still be confirmed */
    public const OPEN = ['waiting', 'questioned'];

    protected $table = 'biz_inbox';

    protected $fillable = ['from_shop_id', 'kind', 'source_id', 'payload', 'status', 'note', 'result_id'];

    protected $casts = ['payload' => 'array', 'withdrawn_at' => 'datetime'];

    /** @return BelongsTo<User, $this> */
    public function fromShop(): BelongsTo
    {
        return $this->belongsTo(User::class, 'from_shop_id');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    /** What it adds to the difference between the two shops' balances while only one side has it, in laari. */
    public function differenceLaari(): int
    {
        $amount = \App\Business\Support\Num::toInt((string) ($this->kind === 'bill' ? ($this->payload['total'] ?? '0') : ($this->payload['amount'] ?? '0')), \App\Business\Support\Num::MONEY);

        return $this->kind === 'payment' && ($this->payload['direction'] ?? '') === 'in' ? -$amount : $amount;
    }
}
