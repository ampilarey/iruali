<?php

namespace App\Notifications;

use App\Models\ProductQuestion;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * A customer asked a question on a product's page: the shop hears on Telegram (when connected, with "Messages"
 * ticked) and can answer by replying to the message there (TelegramReplies). No email: the Seller Centre's
 * Questions page lists them, as before.
 */
class NewProductQuestion extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public ProductQuestion $question) {}

    public function via(object $notifiable): array
    {
        return \App\Notifications\Channels\TelegramChannel::with([], $notifiable, 'shop');
    }

    public function toTelegram(object $notifiable): \App\Services\Telegram\TelegramText
    {
        $product = $this->question->product;
        $message = \App\Services\Telegram\TelegramText::shop('message',
            'Question about '.Str::limit((string) $product?->getTranslation('name', 'en', false), 60).":\n\"".Str::limit((string) $this->question->question, 500)."\"\n\nReply to this message to answer it on the product's page.",
            route('seller.questions'));
        $message->card = 'q:'.$this->question->id;

        return $message;
    }
}
