<?php

namespace App\Business\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** How much of a payment went to one document. */
class PaymentDoc extends BusinessModel
{
    public $timestamps = false;

    protected $table = 'biz_payment_docs';

    protected $fillable = ['payment_id', 'doc_id', 'amount'];

    protected $casts = ['amount' => 'decimal:2'];

    /** @return BelongsTo<Payment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    /** @return BelongsTo<Doc, $this> */
    public function doc(): BelongsTo
    {
        return $this->belongsTo(Doc::class);
    }
}
