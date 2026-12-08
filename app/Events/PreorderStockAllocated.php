<?php

namespace App\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Stock that arrived (or was on the shelf) went to a waiting pre-order line: $quantity more of its
 * units were taken, $allocated of them in all so far (PreorderService::receiveStock()).
 */
class PreorderStockAllocated implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public int $orderItemId, public int $quantity, public int $allocated) {}
}
