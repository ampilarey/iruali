<?php

namespace App\Business\Models;

use App\Business\Support\Num;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Money paid to a supplier (out) or by a customer (in), and the documents it paid (PaymentService). */
class Payment extends BusinessModel
{
    public const METHODS = ['cash', 'transfer', 'cheque', 'other'];

    protected $table = 'biz_payments';

    protected $fillable = ['party_id', 'direction', 'against', 'amount', 'date', 'account_id', 'method', 'reference', 'note', 'created_by'];

    protected $casts = ['date' => 'date', 'amount' => 'decimal:2', 'voided_at' => 'datetime'];

    /** @return BelongsTo<Party, $this> */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** @return HasMany<PaymentDoc, $this> */
    public function docs(): HasMany
    {
        return $this->hasMany(PaymentDoc::class);
    }

    public function amountLaari(): int
    {
        return Num::toInt((string) $this->amount, Num::MONEY);
    }
}
