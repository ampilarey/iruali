<?php

namespace App\Notifications\Channels;

use App\Models\TelegramLink;
use App\Models\User;
use App\Services\Telegram;
use App\Services\Telegram\TelegramSender;
use App\Services\Telegram\TelegramText;
use Illuminate\Notifications\Notification;

/**
 * The "telegram" notification channel: a notification implements toTelegram($notifiable), returning
 * a TelegramText (or null for "nothing to say"). A shop's message goes to every chat the shop
 * connected that wants the event; a customer's to their own chat.
 */
class TelegramChannel
{
    public function __construct(protected TelegramSender $sender) {}

    public function send(object $notifiable, Notification $notification): void
    {
        if (! $notifiable instanceof User || ! method_exists($notification, 'toTelegram')) {
            return;
        }
        $message = $notification->toTelegram($notifiable);
        if ($message instanceof TelegramText && trim($message->text) !== '') {
            $this->sender->notify($notifiable, $message);
        }
    }

    /**
     * The notification's channels, with "telegram" added when this account has a connected chat
     * for the audience ("shop": the shop's chats; "customer": their own).
     *
     * @param  list<string>  $channels
     * @return list<string>
     */
    public static function with(array $channels, object $notifiable, string $audience): array
    {
        if (! $notifiable instanceof User || ! Telegram::configured() || $notifiable->isSmokeTest()) {
            return $channels;
        }
        $connected = $audience === 'shop'
            ? TelegramLink::active()->where('shop_id', $notifiable->id)->whereIn('scope', TelegramLink::SHOP_SCOPES)->exists()
            : TelegramLink::active()->where('user_id', $notifiable->id)->where('scope', TelegramLink::CUSTOMER)->exists();

        return $connected ? array_values(array_unique([...$channels, 'telegram'])) : $channels;
    }
}
