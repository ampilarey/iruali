<?php

namespace App\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Units of an order line went back on sale: a cancelled order or shop part ($key "cancel"), or a
 * return restocked ("return:{return line id}"). The key is the same however often it is heard.
 */
class OrderStockPutBack implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public int $orderItemId, public int $quantity, public string $key) {}
}
