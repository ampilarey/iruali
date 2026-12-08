<?php

namespace App\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** A shop's payout was paid: recorded as paid at once, or its batch marked paid (PayoutService). */
class PayoutPaid implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public int $payoutId) {}
}
