<?php

namespace App\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** A shop was rejected and can no longer sell (ShopApprovalService::rejectShop()). */
class ShopClosed implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public int $shopId) {}
}
