<?php

namespace App\Jobs;

use App\Services\Telegram\TelegramSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * A Telegram message Telegram could not take a moment ago (too many messages at once, or it was not
 * reached): sent again by TelegramSender, which waits longer after each try and gives up after five.
 * Only the Telegram message is sent again, never the email or SMS that went with it.
 */
class RetryTelegramMessage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    /** @param  list<list<array{text: string, data?: string, url?: string}>>  $buttons */
    public function __construct(
        public string $chatId,
        public ?int $linkId,
        public string $event,
        public string $text,
        public array $buttons,
        public bool $urgent,
        public int $attempt,
        public ?string $card = null,
        public ?string $photo = null,
    ) {}

    public function handle(TelegramSender $sender): void
    {
        $sender->retry($this->chatId, $this->linkId, $this->event, $this->text, $this->buttons, $this->urgent, $this->attempt, $this->card, $this->photo);
    }
}
