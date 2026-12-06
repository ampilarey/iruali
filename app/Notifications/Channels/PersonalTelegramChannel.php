<?php

namespace App\Notifications\Channels;

use App\Models\TelegramLink;
use App\Models\User;
use App\Services\Telegram;
use App\Services\Telegram\TelegramSender;
use App\Services\Telegram\TelegramText;
use Illuminate\Notifications\Notification;

/**
 * The answer to something a person started themselves (a listing helper draft): sent to that person's own
 * Telegram chats, whichever way they connected (as a shop owner, shop staff, iruali staff or a customer),
 * never to a shop's group. No event switch: it is a reply to their own action. A notification implements
 * toPersonalTelegram($notifiable), returning a TelegramText or null.
 */
class PersonalTelegramChannel
{
    public function __construct(protected TelegramSender $sender) {}

    /** @return \Illuminate\Support\Collection<int, TelegramLink> the person's own active private chats, one link each */
    public static function chats(User $user): \Illuminate\Support\Collection
    {
        return TelegramLink::active()->where('user_id', $user->id)->where('chat_type', 'private')->get()->unique('chat_id')->values();
    }

    /**
     * The notification's channels, with this one added when the person has a chat of their own.
     *
     * @param  list<string>  $channels
     * @return list<string>
     */
    public static function with(array $channels, object $notifiable): array
    {
        if (! $notifiable instanceof User || ! Telegram::configured() || $notifiable->isSmokeTest() || self::chats($notifiable)->isEmpty()) {
            return $channels;
        }

        return array_values(array_unique([...$channels, self::class]));
    }

    public function send(object $notifiable, Notification $notification): void
    {
        if (! $notifiable instanceof User || ! method_exists($notification, 'toPersonalTelegram')) {
            return;
        }
        $message = $notification->toPersonalTelegram($notifiable);
        if (! $message instanceof TelegramText || trim($message->text) === '') {
            return;
        }
        foreach (self::chats($notifiable) as $link) {
            $this->sender->deliver($link, $message->event, $message->body(), $message->buttons);
        }
    }
}
