<?php

namespace App\Services\Telegram;

use App\Models\TelegramLink;
use App\Models\TelegramMessage;
use App\Models\User;
use App\Notifications\TelegramStopped;
use App\Services\Sms\SmsManager;
use App\Services\Telegram;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Sends a message to the connected chats it is for, keeps the log, and switches off a chat that
 * blocked the bot or is gone (telling the shop's owner by email).
 */
class TelegramSender
{
    public function __construct(protected Telegram $telegram) {}

    /**
     * The chats a message for this account goes to.
     *
     * @return Collection<int, TelegramLink>
     */
    public function recipients(User $notifiable, TelegramText $message): Collection
    {
        $links = $message->audience === 'shop'
            ? TelegramLink::active()->where('shop_id', $notifiable->id)->whereIn('scope', TelegramLink::SHOP_SCOPES)->get()
            : TelegramLink::active()->where('user_id', $notifiable->id)->where('scope', TelegramLink::CUSTOMER)->get();

        return $links->filter(fn (TelegramLink $link) => $link->wants($message->event))->unique('chat_id')->values();
    }

    public function notify(User $notifiable, TelegramText $message): int
    {
        $sent = 0;
        foreach ($this->recipients($notifiable, $message) as $link) {
            $sent += $this->deliver($link, $message->event, $message->body(), $message->buttons) ? 1 : 0;
        }

        return $sent;
    }

    /** @param  list<list<array{text: string, data?: string, url?: string}>>  $buttons */
    public function deliver(TelegramLink $link, string $event, string $text, array $buttons = []): bool
    {
        $urgent = (bool) config('telegram.shop_events.'.$event.'.urgent', false) || ($link->scope === TelegramLink::TEAM && in_array($event, (array) config('telegram.team_urgent'), true));
        $silent = ! $urgent && SmsManager::quietUntil() !== null;
        $result = $this->telegram->send($link->chat_id, $text, $silent, $buttons);

        $log = new TelegramMessage;
        $log->forceFill([
            'telegram_link_id' => $link->id, 'chat_id' => $link->chat_id, 'event' => $event, 'text' => mb_substr($text, 0, 2000),
            'status' => $result['ok'] ? 'sent' : 'failed', 'error' => $result['error'] ? mb_substr($result['error'], 0, 250) : null,
        ])->save();

        if ($result['ok']) {
            $link->forceFill(['last_delivered_at' => now()])->save();
        } elseif ($result['gone']) {
            $this->stopped($link, 'blocked');
        }

        return $result['ok'];
    }

    /**
     * The chat can no longer be reached (blocked, removed from the group): switched off, and for a
     * shop its owner is told by email, so nobody waits for messages that no longer come.
     */
    public function stopped(TelegramLink $link, string $reason): void
    {
        if (! $link->active) {
            return;
        }
        $link->stop($reason);
        if (! in_array($link->scope, TelegramLink::SHOP_SCOPES, true)) {
            return;
        }
        try {
            $owner = $link->shop;
            if ($owner && filled($owner->email) && ! $owner->isSmokeTest()) {
                $owner->notify(new TelegramStopped($link));
            }
        } catch (Throwable $e) {
            report($e);
        }
    }
}
