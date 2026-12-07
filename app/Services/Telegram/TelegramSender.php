<?php

namespace App\Services\Telegram;

use App\Jobs\RetryTelegramMessage;
use App\Models\Setting;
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
            $sent += $this->deliver($link, $message->event, $message->body(), $message->buttons, 1, $message->card) ? 1 : 0;
        }

        return $sent;
    }

    /** @param  list<list<array{text: string, data?: string, url?: string}>>  $buttons */
    public function deliver(TelegramLink $link, string $event, string $text, array $buttons = [], int $attempt = 1, ?string $card = null, ?string $photo = null): bool
    {
        $urgent = (bool) config('telegram.shop_events.'.$event.'.urgent', false) || ($link->scope === TelegramLink::TEAM && in_array($event, (array) config('telegram.team_urgent'), true));

        return $this->send($link->chat_id, $link, $event, $text, $buttons, $urgent, $attempt, $card, $photo);
    }

    /**
     * The team's Telegram group (Admin → Team alerts): logged, quiet at night unless urgent, tried again
     * when Telegram is busy, and noticed when the group is gone, like every other chat.
     */
    /** @param  list<list<array{text: string, data?: string, url?: string}>>  $buttons */
    public function deliverToTeamGroup(string $chatId, string $event, string $text, array $buttons = [], int $attempt = 1, ?string $card = null, ?string $photo = null): bool
    {
        return $this->send($chatId, null, $event, $text, $buttons, in_array($event, (array) config('telegram.team_urgent'), true), $attempt, $card, $photo);
    }

    /** How many times a message is tried before it counts as failed */
    public const TRIES = 5;

    /** @param  list<list<array{text: string, data?: string, url?: string}>>  $buttons */
    protected function send(string $chatId, ?TelegramLink $link, string $event, string $text, array $buttons, bool $urgent, int $attempt, ?string $card = null, ?string $photo = null): bool
    {
        $silent = ! $urgent && SmsManager::quietUntil() !== null;
        $result = $this->telegram->send($chatId, $text, $silent, $buttons, $photo);

        // A group that became a "supergroup" has a new id: follow it, and send there now
        if (! $result['ok'] && $result['migrated_to'] !== null) {
            $this->moved($chatId, $result['migrated_to']);
            $link?->refresh();
            $chatId = $result['migrated_to'];
            $result = $this->telegram->send($chatId, $text, $silent, $buttons, $photo);
        }

        $retry = ! $result['ok'] && ! $result['gone'] && $result['retry_after'] !== null && $attempt < self::TRIES;
        $log = new TelegramMessage;
        $log->forceFill([
            'telegram_link_id' => $link?->id, 'chat_id' => $chatId, 'message_id' => is_numeric($result['message_id']) ? (int) $result['message_id'] : null,
            'event' => $event, 'card' => $card, 'text' => mb_substr($text, 0, 2000), 'attempt' => $attempt,
            'status' => $result['ok'] ? 'sent' : ($retry ? 'retrying' : 'failed'), 'error' => $result['error'] ? mb_substr($result['error'], 0, 250) : null,
        ])->save();
        $this->lastMessage = $log;

        if ($result['ok']) {
            $link?->forceFill(['last_delivered_at' => now()])->save();
            if ($link === null) {
                Setting::set(['telegram_group_problem' => '']);
            }
        } elseif ($result['gone']) {
            if ($link) {
                $this->stopped($link, 'blocked');
            } else {
                Setting::set(['telegram_group_problem' => 'Telegram says the team group is gone or the bot was removed from it ('.$result['error'].'). Add the bot to the group again, or pick another group.']);
            }
        } elseif ($retry) {
            // Busy (too many messages) or not reached: tried again later, waiting longer each time
            RetryTelegramMessage::dispatch($chatId, $link?->id, $event, $text, $buttons, $urgent, $attempt + 1, $card, $photo)
                ->delay(now()->addSeconds(max((int) $result['retry_after'], 15 * 2 ** ($attempt - 1))));
        }

        return $result['ok'];
    }

    /** The log line of the last message sent (its message_id lets the bot edit it later) */
    public ?TelegramMessage $lastMessage = null;

    /** Another try of a message Telegram could not take before (RetryTelegramMessage). */
    public function retry(string $chatId, ?int $linkId, string $event, string $text, array $buttons, bool $urgent, int $attempt, ?string $card = null, ?string $photo = null): bool
    {
        $link = $linkId ? TelegramLink::find($linkId) : null;
        if ($linkId && (! $link || ! $link->active)) {
            return false; // switched off meanwhile
        }

        return $this->send($link !== null ? $link->chat_id : $chatId, $link, $event, $text, $buttons, $urgent, $attempt, $card, $photo);
    }

    /** Every connection (and the team group setting) follows a group to its new id. */
    public function moved(string $old, string $new): void
    {
        TelegramLink::where('chat_id', $old)->update(['chat_id' => $new, 'chat_type' => 'supergroup']);
        if ((string) Setting::get('telegram_chat_id') === $old) {
            Setting::set(['telegram_chat_id' => $new]);
        }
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
