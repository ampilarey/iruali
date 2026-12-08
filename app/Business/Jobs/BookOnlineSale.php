<?php

namespace App\Business\Jobs;

use App\Business\Listings\OnlineSales;
use App\Business\Support\BusinessContext;
use App\Models\SellerOrder;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** An order was paid (part 10): the shop's part with linked lines that went out is booked as an online sale. */
class BookOnlineSale implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public function __construct(public int $partId) {}

    public function handle(OnlineSales $sales): void
    {
        $part = SellerOrder::query()->find($this->partId);
        $shop = $part?->seller_id ? User::query()->find($part->seller_id) : null;
        if ($part === null || $shop === null) {
            return;
        }
        BusinessContext::for($shop, fn () => $sales->sync($part));
    }
}
