<?php

namespace App\Services\Telegram;

use App\Models\Setting;
use App\Models\TelegramLink;
use App\Services\Telegram;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Reads what people sent the iruali bot (the site asks Telegram; Telegram never calls the site):
 * /start with a connect code, /stop, the bot being blocked or removed from a group, and a group
 * getting a new id. Run every minute (telegram:poll) and while someone is connecting.
 */
class TelegramInbox
{
    public function __construct(protected Telegram $telegram, protected TelegramConnect $connect, protected TelegramSender $sender) {}

    /** Returns how many updates were read. */
    public function poll(): int
    {
        if (! Telegram::configured()) {
            return 0;
        }
        // One reader at a time: Telegram refuses two getUpdates at once, and an update must be handled once
        $lock = Cache::lock('telegram.poll', 30);
        if (! $lock->get()) {
            return 0;
        }

        try {
            $offset = (int) Setting::get('telegram_update_offset');
            $updates = $this->telegram->updates($offset > 0 ? $offset : null);
            foreach ($updates as $update) {
                try {
                    $this->handle($update);
                } catch (Throwable $e) {
                    report($e);
                }
                $offset = max($offset, (int) ($update['update_id'] ?? 0) + 1);
            }
            if ($updates !== []) {
                Setting::set(['telegram_update_offset' => (string) $offset]);
            }

            return count($updates);
        } finally {
            $lock->release();
        }
    }

    /** @param  array<string, mixed>  $update */
    protected function handle(array $update): void
    {
        $chat = $update['message']['chat'] ?? $update['my_chat_member']['chat'] ?? $update['channel_post']['chat'] ?? null;
        if (! is_array($chat) || ! isset($chat['id'])) {
            return;
        }
        $chatId = (string) $chat['id'];
        $this->remember($chat);

        // The bot was blocked (a private chat) or removed from the group
        if (isset($update['my_chat_member'])) {
            if (in_array($update['my_chat_member']['new_chat_member']['status'] ?? '', ['left', 'kicked'], true)) {
                TelegramLink::active()->where('chat_id', $chatId)->get()->each(fn (TelegramLink $link) => $this->sender->stopped($link, 'removed'));
            }

            return;
        }

        $message = $update['message'] ?? null;
        if (! is_array($message)) {
            return;
        }

        // A group that became a "supergroup" has a new id: the connections follow it
        if (isset($message['migrate_to_chat_id'])) {
            $new = (string) $message['migrate_to_chat_id'];
            TelegramLink::where('chat_id', $chatId)->update(['chat_id' => $new, 'chat_type' => 'supergroup']);
            if ((string) Setting::get('telegram_chat_id') === $chatId) {
                Setting::set(['telegram_chat_id' => $new]);
            }

            return;
        }

        $text = trim((string) ($message['text'] ?? ''));
        if (preg_match('/^\/start(?:@\w+)?\s+([A-Za-z0-9_-]{20,64})$/', $text, $m)) {
            $this->telegram->send($chatId, $this->connect->claim($m[1], $chat));
        } elseif (preg_match('/^\/stop(?:@\w+)?$/', $text)) {
            $links = TelegramLink::active()->where('chat_id', $chatId)->get();
            $links->each->stop('stopped');
            $this->telegram->send($chatId, $links->isEmpty()
                ? 'This chat is not connected to iruali.'
                : 'Stopped: iruali will not send messages here any more. You can connect again on iruali at any time.');
        } elseif (($chat['type'] ?? '') === 'private' && $text !== '') {
            $this->telegram->send($chatId, 'This is the iruali notifications bot. Connect it from your account on iruali ("Connect Telegram"). Send /stop to stop messages.');
        }
    }

    /**
     * Groups and channels seen lately, for "Find my group" on Admin → Team alerts.
     *
     * @param  array<string, mixed>  $chat
     */
    protected function remember(array $chat): void
    {
        if (($chat['type'] ?? '') === 'private') {
            return;
        }
        $chats = (array) Cache::get('telegram.recent_chats', []);
        $chats[(string) $chat['id']] = ['id' => (string) $chat['id'], 'title' => (string) ($chat['title'] ?? $chat['id'])];
        Cache::put('telegram.recent_chats', array_slice($chats, -20, null, true), now()->addDay());
    }
}
