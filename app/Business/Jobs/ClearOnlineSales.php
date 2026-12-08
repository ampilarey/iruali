<?php

namespace App\Business\Jobs;

use App\Business\Listings\OnlineSales;
use App\Business\Support\BusinessContext;
use App\Models\SellerPayout;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * A payout was paid (part 10): what iruali still owes the shop on the online sales of the paid parts is
 * recorded as received into the bank (OnlineSales::clear()), whatever has happened to the listings or
 * the stock feature since. A repeat finds nothing left open.
 */
class ClearOnlineSales implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public function __construct(public int $payoutId) {}

    public function handle(OnlineSales $sales): void
    {
        $payout = SellerPayout::query()->with('seller')->find($this->payoutId);
        if ($payout === null || $payout->seller === null || $payout->status !== 'paid') {
            return;
        }
        BusinessContext::for($payout->seller, fn () => $sales->clear($payout));
    }
}
