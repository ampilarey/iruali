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
     * $photo: the https address of a picture to show under the words.
     * $buttons: rows of buttons under the message, each ['text' => …, 'data' => …] (pressed: a
     * callback TelegramInbox handles) or ['text' => …, 'url' => …].
     * $menu: the buttons that stay at the bottom of the chat (TelegramMenu), on a message without $buttons:
     * rows of words, an empty list to take the panel away, null to leave it as it is.
     *
     * @param  list<list<array{text: string, data?: string, url?: string}>>  $buttons
     * @param  list<list<string>>|null  $menu
     *                                         Returns: ok; error; gone (the chat blocked the bot or no longer exists); retry_after (seconds to wait
     *                                         before trying again: Telegram was busy or not reached); migrated_to (the group's new id); message_id.
     * @return array{ok: bool, error: ?string, gone: bool, retry_after: ?int, migrated_to: ?string, message_id: mixed}
     */
    public function send(string $chatId, string $text, bool $silent = false, array $buttons = [], ?string $photo = null, ?array $menu = null): array
    {
        if (! self::configured() || trim($chatId) === '') {
            return ['ok' => false, 'error' => 'Telegram is not set up', 'gone' => false, 'retry_after' => null, 'migrated_to' => null, 'message_id' => null];
        }

        // A photo stored on this site is uploaded to Telegram, just above the words. Telegram fetching it by its
        // address fails when the hosting's bot check answers Telegram with a waiting page instead of the picture
        if ($photo && $this->uploadPhoto(trim($chatId), $photo)) {
            $photo = null;
        }

        try {
            $response = Http::timeout(10)->acceptJson()->post($this->url('sendMessage'), [
                'chat_id' => trim($chatId),
                'text' => self::fit($text),
                'disable_notification' => $silent,
                // $photo (one not stored here): shown large under the words; otherwise no link previews
            ] + ($photo ? ['link_preview_options' => ['url' => $photo, 'prefer_large_media' => true, 'show_above_text' => false]] : ['disable_web_page_preview' => true])
              + ($buttons === [] ? self::menu($menu) : ['reply_markup' => self::keyboard($buttons)]));
            $ok = $response->successful() && ($response->json('ok') === true);
            $error = $ok ? null : self::redact((string) ($response->json('description') ?? 'HTTP '.$response->status()));
            // 403: blocked by the user, or the bot was removed from the group. 400 "chat not found": deleted
            $gone = ! $ok && ($response->status() === 403 || ($response->status() === 400 && str_contains(strtolower((string) $error), 'chat not found')));
            // 429 "too many requests" (wait retry_after seconds) and Telegram's own trouble (5xx): worth another try
            $retryAfter = $ok ? null : ($response->status() === 429 ? max(1, (int) $response->json('parameters.retry_after', 5)) : ($response->serverError() ? 30 : null));
            $migrated = $response->json('parameters.migrate_to_chat_id');

            return ['ok' => $ok, 'error' => $error, 'gone' => $gone, 'retry_after' => $retryAfter,
                'migrated_to' => $ok || $migrated === null ? null : (string) $migrated, 'message_id' => $ok ? $response->json('result.message_id') : null];
        } catch (Throwable $e) {
            // Could not reach Telegram (timeout, network): try again later
            return ['ok' => false, 'error' => mb_substr(self::redact($e->getMessage()), 0, 300), 'gone' => false, 'retry_after' => 30, 'migrated_to' => null, 'message_id' => null];
        }
    }

    /** Photos Telegram takes in sendPhoto: 10 MB at most */
    protected const MAX_PHOTO_BYTES = 10 * 1024 * 1024;

    /**
     * Send a photo stored on the public disk (given by its address) as a message of its own, without a sound.
     * True when it is in the chat, now or from an earlier try of the same message (a retry does not repeat it).
     * False when the photo is not a file here, or Telegram would not take it: the caller falls back to the address.
     */
    protected function uploadPhoto(string $chatId, string $photo): bool
    {
        $path = str_contains($photo, '/storage/') ? rawurldecode(\Illuminate\Support\Str::before(\Illuminate\Support\Str::after($photo, '/storage/'), '?')) : '';
        $disk = \Illuminate\Support\Facades\Storage::disk('public');
        if ($path === '' || str_contains($path, '..') || ! preg_match('/\.(jpe?g|png|webp)$/i', $path)) {
            return false;
        }
        $sent = 'telegram.photo.'.md5($chatId.'|'.$path);
        if (\Illuminate\Support\Facades\Cache::has($sent)) {
            return true;
        }

        try {
            if (! $disk->exists($path) || $disk->size($path) > self::MAX_PHOTO_BYTES) {
                return false;
            }
            $response = Http::timeout(20)->acceptJson()
                ->attach('photo', (string) $disk->get($path), basename($path))
                ->post($this->url('sendPhoto'), ['chat_id' => $chatId, 'disable_notification' => 'true']);
            if ($response->successful() && $response->json('ok') === true) {
                \Illuminate\Support\Facades\Cache::put($sent, 1, now()->addMinutes(10));

                return true;
            }
        } catch (Throwable) {
            // not reached, or the file could not be read: the words still go, with the address as before
        }

        return false;
    }

    /**
     * Edit a message the bot sent earlier (an order card following its order). "Message is not modified"
     * counts as done.
     *
     * @param  list<list<array{text: string, data?: string, url?: string}>>  $buttons
     */
    public function edit(string $chatId, int $messageId, string $text, array $buttons = []): bool
    {
        $result = $this->call('editMessageText', [
            'chat_id' => $chatId, 'message_id' => $messageId, 'text' => self::fit($text), 'disable_web_page_preview' => true,
            'reply_markup' => self::keyboard($buttons),
        ]);

        return $result['ok'] || str_contains(strtolower((string) $result['error']), 'not modified');
    }

    /**
     * The panel of buttons at the bottom of a chat, as Telegram wants it.
     *
     * @param  list<list<string>>|null  $rows
     * @return array<string, mixed>
     */
    protected static function menu(?array $rows): array
    {
        return match (true) {
            $rows === null => [],
            $rows === [] => ['reply_markup' => ['remove_keyboard' => true]],
            default => ['reply_markup' => ['keyboard' => array_map(fn (array $row) => array_map(fn (string $label) => ['text' => $label], $row), $rows), 'resize_keyboard' => true, 'is_persistent' => true]],
        };
    }

    /**
     * @param  list<list<array{text: string, data?: string, url?: string}>>  $buttons
     * @return array{inline_keyboard: list<list<array<string, string>>>}
     */
    public static function keyboard(array $buttons): array
    {
        return ['inline_keyboard' => array_map(
            fn (array $row) => array_map(fn (array $b) => isset($b['url']) ? ['text' => $b['text'], 'url' => $b['url']] : ['text' => $b['text'], 'callback_data' => (string) ($b['data'] ?? '')], $row),
            $buttons
        )];
    }

    /**
     * A file someone sent the bot (a photo), 8 MB at most. Null when it cannot be had.
     */
    public function download(string $fileId): ?string
    {
        $file = $this->call('getFile', ['file_id' => $fileId]);
        $path = is_array($file['result']) ? (string) ($file['result']['file_path'] ?? '') : '';
        if (! $file['ok'] || $path === '' || (int) ($file['result']['file_size'] ?? 0) > 8 * 1024 * 1024) {
            return null;
        }
        try {
            $response = Http::timeout(20)->get('https://api.telegram.org/file/bot'.self::token().'/'.ltrim($path, '/'));

            return $response->successful() && strlen($response->body()) <= 8 * 1024 * 1024 ? $response->body() : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** Telegram takes 4,096 characters: a longer text is cut in the middle, keeping a link on its last line. */
    public static function fit(string $text, int $max = 4000): string
    {
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        $lines = explode("\n", rtrim($text));
        $last = end($lines);
        $tail = preg_match('#^https?://\S+$#', trim((string) $last)) ? "\n".trim((string) $last) : '';

        return rtrim(mb_substr($tail === '' ? $text : implode("\n", array_slice($lines, 0, -1)), 0, $max - mb_strlen($tail) - 2)).'…'.$tail;
    }

    /** The bot token never goes into a log or onto a page: Telegram's addresses carry it. */
    public static function redact(string $text): string
    {
        $token = self::token();
        $text = $token ? str_replace($token, '***', $text) : $text;

        return (string) preg_replace('#bot\d{6,12}:[A-Za-z0-9_-]{30,60}#', 'bot***', $text);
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

            return ['ok' => $ok, 'result' => $response->json('result'), 'error' => $ok ? null : self::redact((string) ($response->json('description') ?? 'HTTP '.$response->status()))];
        } catch (Throwable $e) {
            return ['ok' => false, 'result' => null, 'error' => mb_substr(self::redact($e->getMessage()), 0, 300)];
        }
    }

    /** The bot's menu of commands (each answers only where it applies: a shop's chat, a customer's, the team's) */
    public const COMMANDS = [
        'orders' => 'Shops: orders waiting to be packed or sent',
        'stock' => 'Shops: change a listing\'s stock (not one linked to Business tools)',
        'preorders' => 'Shops: pre-orders waiting for your yes',
        'holiday' => 'Shops: holiday mode on or off',
        'today' => 'Today\'s orders and sales',
        'myorders' => 'Customers: your latest orders',
        'track' => 'Customers: where an order is',
        'waiting' => 'iruali team: everything waiting for you',
        'menu' => 'Show the buttons',
        'help' => 'What this bot can do here',
        'stop' => 'Stop messages in this chat',
    ];

    public function setCommands(): bool
    {
        return $this->call('setMyCommands', ['commands' => array_map(fn ($command, $description) => ['command' => $command, 'description' => $description], array_keys(self::COMMANDS), self::COMMANDS)])['ok'];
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

    /**
     * The address Telegram calls for this bot when it is another site's (the same token saved on
     * test.iruali.mv and iruali.mv): null when it is this site's, or nobody's.
     */
    public function webhookElsewhere(): ?string
    {
        $info = $this->call('getWebhookInfo');
        $url = $info['ok'] && is_array($info['result']) ? (string) ($info['result']['url'] ?? '') : '';

        return $url !== '' && rtrim($url, '/') !== rtrim(route('telegram.webhook'), '/') ? $url : null;
    }

    /** Back to the site asking Telegram every minute (works on any host). */
    public function usePolling(): void
    {
        // Never take the bot from another site that uses the same token (it would stop working there)
        if ($this->webhookElsewhere() === null) {
            $this->call('deleteWebhook');
        }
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
