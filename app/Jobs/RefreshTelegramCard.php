<?php

namespace App\Jobs;

use App\Models\SellerOrder;
use App\Services\Telegram\TelegramCards;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** A shop's part of an order moved on: its Telegram cards say so (TelegramCards), from the queue. */
class RefreshTelegramCard implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;

    public function __construct(public int $partId) {}

    public function handle(TelegramCards $cards): void
    {
        $part = SellerOrder::with('order')->find($this->partId);
        if ($part) {
            $cards->refresh($part);
        }
    }
}
