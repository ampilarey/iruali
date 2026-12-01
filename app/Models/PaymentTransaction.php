<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentTransaction extends Model
{
    /** States after which BML will not change the transaction any more (except refunds). */
    public const FINAL_FAILED = ['CANCELLED', 'FAILED', 'EXPIRED', 'VOIDED'];

    /**
     * BML will not let today's API key read this transaction, while it reads others: it was made with other keys
     * (BML's test keys before the switch to live ones, say). Nothing more can be learnt about it, so it is left alone.
     */
    public const UNREADABLE = 'UNREADABLE';

    // purpose: deposit or balance on a pre-order with a booking fee (App\Services\BookingFeeService); null pays the whole order
    protected $fillable = ['order_id', 'gateway', 'purpose', 'transaction_id', 'local_id', 'amount', 'currency', 'state', 'payment_url', 'response', 'confirmed_at'];

    protected $casts = [
        'amount' => 'integer',
        'response' => 'array',
        'confirmed_at' => 'datetime',
    ];

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function isConfirmed(): bool
    {
        return $this->state === 'CONFIRMED';
    }

    public function hasFailed(): bool
    {
        return in_array($this->state, self::FINAL_FAILED, true);
    }
}
