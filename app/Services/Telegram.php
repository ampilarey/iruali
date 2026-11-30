<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Posts messages to a Telegram chat through a bot (TELEGRAM_BOT_TOKEN from @BotFather), for team
 * alerts. The bot must be a member of the group. Never throws.
 */
class Telegram
{
    public static function configured(): bool
    {
        return self::token() !== null;
    }

    /**
     * The bot's token: the one an admin saved on Admin → Telegram (kept encrypted, never shown
     * again), or else TELEGRAM_BOT_TOKEN from the server's .env.
     */
    public static function token(): ?string
    {
        $saved = (string) \App\Models\Setting::get('telegram_bot_token');
        if ($saved !== '') {
            try {
                return (string) \Illuminate\Support\Facades\Crypt::decryptString($saved);
            } catch (Throwable) {
                // Saved under another APP_KEY: unreadable, so the .env one (or none) is used
            }
        }
        $env = (string) config('services.telegram.bot_token');

        return $env !== '' ? $env : null;
    }

    /** Whether the token in use is the one saved in Admin (and not the .env one). */
    public static function savedInAdmin(): bool
    {
        return (string) \App\Models\Setting::get('telegram_bot_token') !== '';
    }

    /**
     * Ask Telegram who this token is (getMe), before it is saved.
     *
     * @return array{ok: bool, username: ?string, error: ?string}
     */
    public function check(string $token): array
    {
        try {
            $response = Http::timeout(10)->acceptJson()->get('https://api.telegram.org/bot'.$token.'/getMe');
            $name = (string) $response->json('result.username');

            return $response->successful() && $name !== ''
                ? ['ok' => true, 'username' => $name, 'error' => null]
                : ['ok' => false, 'username' => null, 'error' => (string) ($response->json('description') ?? 'HTTP '.$response->status())];
        } catch (Throwable $e) {
            return ['ok' => false, 'username' => null, 'error' => 'Telegram could not be reached. Try again in a moment.'];
        }
    }

    /**
     * $silent: delivered without a sound (night-time messages that can wait).
     * $buttons: rows of buttons under the message, each ['text' => …, 'data' => …] (pressed: a
     * callback TelegramInbox handles) or ['text' => …, 'url' => …].
     *
     * @param  list<list<array{text: string, data?: string, url?: string}>>  $buttons
     * @return array{ok: bool, error: ?string, gone: bool} gone: the chat blocked the bot or no longer exists
     */
    public function send(string $chatId, string $text, bool $silent = false, array $buttons = []): array
    {
        if (! self::configured() || trim($chatId) === '') {
            return ['ok' => false, 'error' => 'Telegram is not set up', 'gone' => false];
        }

        try {
            $response = Http::timeout(10)->acceptJson()->post($this->url('sendMessage'), [
                'chat_id' => trim($chatId),
                'text' => mb_substr($text, 0, 4000),
                'disable_web_page_preview' => true,
                'disable_notification' => $silent,
            ] + ($buttons === [] ? [] : ['reply_markup' => ['inline_keyboard' => array_map(
                fn (array $row) => array_map(fn (array $b) => isset($b['url']) ? ['text' => $b['text'], 'url' => $b['url']] : ['text' => $b['text'], 'callback_data' => (string) ($b['data'] ?? '')], $row),
                $buttons
            )]]));
            $ok = $response->successful() && ($response->json('ok') === true);
            $error = $ok ? null : (string) ($response->json('description') ?? 'HTTP '.$response->status());
            // 403: blocked by the user, or the bot was removed from the group. 400 "chat not found": deleted
            $gone = ! $ok && ($response->status() === 403 || ($response->status() === 400 && str_contains(strtolower((string) $error), 'chat not found')));

            return ['ok' => $ok, 'error' => $error, 'gone' => $gone];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => mb_substr($e->getMessage(), 0, 300), 'gone' => false];
        }
    }

    /**
     * What people sent the bot since $offset (getUpdates; the site asks, Telegram never calls it).
     *
     * @return list<array<string, mixed>>
     */
    public function updates(?int $offset = null): array
    {
        if (! self::configured()) {
            return [];
        }

        try {
            $result = Http::timeout(10)->acceptJson()->get($this->url('getUpdates'), array_filter([
                'offset' => $offset, 'timeout' => 0, 'limit' => 100,
                'allowed_updates' => json_encode(self::UPDATES),
            ], fn ($v) => $v !== null))->json('result');
        } catch (Throwable) {
            return [];
        }

        return array_values(array_filter((array) $result, 'is_array'));
    }

    /**
     * Any other Bot API method (answerCallbackQuery, editMessageReplyMarkup, setWebhook…). Never throws.
     *
     * @param  array<string, mixed>  $params
     * @return array{ok: bool, result: mixed, error: ?string}
     */
    public function call(string $method, array $params = []): array
    {
        if (! self::configured()) {
            return ['ok' => false, 'result' => null, 'error' => 'Telegram is not set up'];
        }
        try {
            $response = Http::timeout(10)->acceptJson()->post($this->url($method), $params);
            $ok = $response->successful() && $response->json('ok') === true;

            return ['ok' => $ok, 'result' => $response->json('result'), 'error' => $ok ? null : (string) ($response->json('description') ?? 'HTTP '.$response->status())];
        } catch (Throwable $e) {
            return ['ok' => false, 'result' => null, 'error' => mb_substr($e->getMessage(), 0, 300)];
        }
    }

    /** What Telegram is asked to send the bot */
    public const UPDATES = ['message', 'my_chat_member', 'channel_post', 'callback_query'];

    /** "webhook": Telegram calls the site at once. "poll": the site asks every minute. */
    public static function mode(): string
    {
        return (string) \App\Models\Setting::get('telegram_mode') === 'webhook' ? 'webhook' : 'poll';
    }

    /**
     * Ask Telegram to call the site for every message and button (instant). False when Telegram
     * refuses (the site's address must be public https).
     */
    public function useWebhook(): bool
    {
        $secret = \Illuminate\Support\Str::random(48);
        $result = $this->call('setWebhook', [
            'url' => route('telegram.webhook'), 'secret_token' => $secret, 'allowed_updates' => self::UPDATES, 'max_connections' => 5,
        ]);
        if (! $result['ok']) {
            return false;
        }
        \App\Models\Setting::set(['telegram_mode' => 'webhook', 'telegram_webhook_secret' => \Illuminate\Support\Facades\Crypt::encryptString($secret)]);

        return true;
    }

    /** Back to the site asking Telegram every minute (works on any host). */
    public function usePolling(): void
    {
        $this->call('deleteWebhook');
        \App\Models\Setting::set(['telegram_mode' => 'poll', 'telegram_webhook_secret' => '']);
    }

    public static function webhookSecret(): ?string
    {
        $saved = (string) \App\Models\Setting::get('telegram_webhook_secret');
        try {
            return $saved !== '' ? (string) \Illuminate\Support\Facades\Crypt::decryptString($saved) : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** The bot's @username (without the @), for the "Connect Telegram" links; null when it can't be read. */
    public function botUsername(): ?string
    {
        if (! self::configured()) {
            return null;
        }
        $name = \Illuminate\Support\Facades\Cache::get('telegram.bot_username');
        if (! is_string($name) || $name === '') {
            try {
                $name = (string) Http::timeout(10)->acceptJson()->get($this->url('getMe'))->json('result.username');
            } catch (Throwable) {
                $name = '';
            }
            if ($name !== '') {
                \Illuminate\Support\Facades\Cache::put('telegram.bot_username', $name, now()->addDay());
            }
        }

        return $name !== '' ? $name : null;
    }

    /**
     * Groups and channels that wrote to the bot lately (for finding the team group's chat id): kept
     * by TelegramInbox as it reads the updates.
     *
     * @return list<array{id: string, title: string}>
     */
    public function recentChats(): array
    {
        app(\App\Services\Telegram\TelegramInbox::class)->poll();

        return array_values((array) \Illuminate\Support\Facades\Cache::get('telegram.recent_chats', []));
    }

    protected function url(string $method): string
    {
        return 'https://api.telegram.org/bot'.self::token().'/'.$method;
    }
}
