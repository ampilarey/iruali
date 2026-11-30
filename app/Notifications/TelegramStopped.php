<?php

namespace App\Notifications;

use App\Models\TelegramLink;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * To a shop's owner: one of the shop's Telegram chats can no longer be reached, so its
 * notifications stopped (the bot was blocked, or removed from the group).
 */
class TelegramStopped extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public TelegramLink $link) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $chat = $this->link->chat_title ?: $this->link->scopeLabel();

        return (new MailMessage)->salutation(__('The iruali team'))
            ->subject(__('Telegram notifications stopped for :chat', ['chat' => $chat]))
            ->line(__('iruali can no longer send Telegram messages to ":chat": the iruali bot was blocked there or removed from the group.', ['chat' => $chat]))
            ->line(__('Your emails from iruali carry on as before. To get Telegram messages again, connect it again in the Seller Centre.'))
            ->action(__('Open Telegram settings'), route('seller.settings.telegram'));
    }
}
