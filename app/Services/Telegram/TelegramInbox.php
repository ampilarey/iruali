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
    public function __construct(protected Telegram $telegram, protected TelegramConnect $connect, protected TelegramSender $sender, protected TelegramActions $actions) {}

    /**
     * One update, from the webhook or from poll(): handled once, whatever Telegram sends twice. False: it
     * failed and should be read again.
     *
     * @param  array<string, mixed>  $update
     */
    public function receive(array $update): bool
    {
        $id = $update['update_id'] ?? null;
        if ($id !== null && ! Cache::add('telegram.update.'.$id, true, now()->addDay())) {
            return true;
        }
        try {
            $this->handle($update);

            return true;
        } catch (Throwable $e) {
            report($e);
            // Not handled: it may be tried again (three times at most, then it is let go)
            // Counted with get/put: the database cache store's increment() does nothing for a key not there yet
            $failures = (int) Cache::get('telegram.update_failures.'.$id, 0) + 1;
            Cache::put('telegram.update_failures.'.$id, $failures, now()->addDay());
            if ($id !== null && $failures < 3) {
                Cache::forget('telegram.update.'.$id);

                return false;
            }

            return true;
        }
    }

    /** Returns how many updates were read. */
    public function poll(): int
    {
        if (! Telegram::configured()) {
            return 0;
        }
        // Telegram calls the site itself (Telegram::mode()): nothing to ask for, only a look now and then
        // that its calls still arrive. Only a problem seen twice in a row (20 minutes apart) counts, so a
        // deploy's minute offline never moves the bot; and it goes back to instant on its own later.
        if (Telegram::mode() === 'webhook') {
            if (! Cache::add('telegram.webhook_checked', true, now()->addMinutes(10))) {
                return 0;
            }
            $state = $this->webhookState();
            if ($state !== 'broken') {
                Cache::forget('telegram.webhook_suspect');
                // Instant delivery has held for six hours since it came back: the count starts again
                $returned = (string) Setting::get('telegram_webhook_returned_at');
                if ($state === 'ok' && $returned !== '' && \Illuminate\Support\Carbon::parse($returned)->lte(now()->subHours(6))) {
                    Setting::set(['telegram_webhook_fallbacks' => '0', 'telegram_webhook_returned_at' => '']);
                }

                return 0;
            }
            if (! Cache::get('telegram.webhook_suspect')) {
                Cache::put('telegram.webhook_suspect', true, now()->addMinutes(25));

                return 0;
            }
            Cache::forget('telegram.webhook_suspect');
            $this->telegram->usePolling();
            Setting::set(['telegram_webhook_fallback_at' => now()->toIso8601String(), 'telegram_webhook_fallbacks' => (string) ((int) Setting::get('telegram_webhook_fallbacks') + 1)]);
            \App\Support\Audit::record('settings.telegram_bot', null, ['action' => 'webhook_failed_now_polling']);
        } elseif (Cache::add('telegram.elsewhere_checked', true, now()->addMinutes(10))) {
            // Asking every minute: Telegram refuses while another site has the bot (the same token on two sites)
            $elsewhere = $this->telegram->webhookElsewhere();
            Setting::set(['telegram_taken_by' => $elsewhere !== null ? (string) parse_url($elsewhere, PHP_URL_HOST) : '']);
            if ($elsewhere !== null) {
                return 0;
            }
            // Moved to "every minute" by itself earlier: try instant delivery again (at most twice an hour)
            // Waiting longer after each fallback (30 minutes, 1 hour, 2 hours… a day at most): on a host that
            // never lets Telegram in, the bot stays on "every minute" instead of going back and forth
            $fallbacks = max(1, (int) Setting::get('telegram_webhook_fallbacks'));
            $wait = min(30 * 2 ** ($fallbacks - 1), 1440);
            $since = \Illuminate\Support\Carbon::parse((string) (Setting::get('telegram_webhook_fallback_at') ?: 'now'));
            if ((string) Setting::get('telegram_webhook_fallback_at') !== '' && $since->lte(now()->subMinutes($wait)) && $this->telegram->useWebhook()) {
                Setting::set(['telegram_webhook_fallback_at' => '', 'telegram_webhook_returned_at' => now()->toIso8601String()]);
                \App\Support\Audit::record('settings.telegram_bot', null, ['action' => 'back_to_webhook']);

                return 0;
            }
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
                if (! $this->receive($update)) {
                    break; // read again next minute, from this one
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

    /**
     * "ok"; "broken": Telegram has updates it could not deliver to the site lately (the host refused its
     * calls) or no address at all; "elsewhere": another site took the bot (left alone, and shown on Admin →
     * Telegram: moving it back would break that site).
     */
    protected function webhookState(): string
    {
        $info = $this->telegram->call('getWebhookInfo');
        if (! $info['ok'] || ! is_array($info['result'])) {
            return 'ok';
        }
        $url = (string) ($info['result']['url'] ?? '');
        if ($url !== '' && rtrim($url, '/') !== rtrim(route('telegram.webhook'), '/')) {
            Setting::set(['telegram_taken_by' => (string) parse_url($url, PHP_URL_HOST)]);

            return 'elsewhere';
        }
        Setting::set(['telegram_taken_by' => '']);
        $lastError = (int) ($info['result']['last_error_date'] ?? 0);

        return $url === '' || ((int) ($info['result']['pending_update_count'] ?? 0) > 0 && $lastError > now()->subMinutes(15)->getTimestamp()) ? 'broken' : 'ok';
    }

    /** @param  array<string, mixed>  $update */
    protected function handle(array $update): void
    {
        if (isset($update['callback_query']) && is_array($update['callback_query'])) {
            $this->pressed($update['callback_query']);

            return;
        }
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
            $this->sender->moved($chatId, (string) $message['migrate_to_chat_id']);

            return;
        }

        // A product photo in someone's own chat: a listing helper draft for their shop (ShopTools)
        // A guided Business tools entry in progress takes what is typed or sent (BusinessFlows), except other commands
        $flowText = TelegramMenu::command(trim((string) ($message['text'] ?? ''))) ?? trim((string) ($message['text'] ?? ''));
        if (($chat['type'] ?? '') === 'private' && ($flow = app(BusinessFlows::class)->active($chatId)) !== null
            && (! str_starts_with($flowText, '/') || preg_match('/^\/cancel\b/', $flowText))) {
            // The same twenty messages a minute per chat as everything else below (each answer here writes and replies)
            if (! \Illuminate\Support\Facades\RateLimiter::attempt('telegram-chat:'.$chatId, 20, fn () => true, 60)) {
                return;
            }
            $from = (string) ($message['from']['id'] ?? $chatId);
            $said = isset($message['photo']) ? app(BusinessFlows::class)->photo($flow, $message, $from) : app(BusinessFlows::class)->text($flow, $flowText, $from);
            foreach ($said as $card) {
                $this->telegram->send($chatId, $card['text'], false, $card['buttons']);
            }

            return;
        }
        if (isset($message['photo']) && ($chat['type'] ?? '') === 'private') {
            if (\Illuminate\Support\Facades\RateLimiter::attempt('telegram-photo:'.$chatId, 12, fn () => true, 60) && ($said = app(ShopTools::class)->photo($message, $chatId)) !== null) {
                if ($said !== '') {
                    $this->telegram->send($chatId, $said);
                }

                return;
            }
        }
        $text = trim((string) ($message['text'] ?? ''));
        // A button of the panel at the bottom of the chat sends its words: they stand for a command (TelegramMenu)
        $text = TelegramMenu::command($text) ?? ($text === '/menu' ? '/help' : $text);
        // Plain answers in a person's own chat carry that panel, so it is there and up to date
        $say = fn (string $words) => $this->telegram->send($chatId, $words, false, [], null,
            app(TelegramMenu::class)->rows($chatId, (string) ($chat['type'] ?? ''), TelegramLink::active()->where('chat_id', $chatId)->get()));
        // Twenty answers a minute per chat at most: a chat sending a flood gets silence, not a flood back
        if ($text !== '' && ! \Illuminate\Support\Facades\RateLimiter::attempt('telegram-chat:'.$chatId, 20, fn () => true, 60)) {
            return;
        }
        // Telegram's "Reply" to a message the bot sent about a conversation or a question: the answer (TelegramReplies)
        $repliedTo = $message['reply_to_message']['message_id'] ?? null;
        if ($repliedTo !== null && $text !== '' && ! str_starts_with($text, '/')
            && ($answer = app(TelegramReplies::class)->handle($chatId, (string) ($message['from']['id'] ?? ''), (int) $repliedTo, $text)) !== null) {
            $say($answer);

            return;
        }
        if (preg_match('/^\/start(?:@\w+)?\s+([A-Za-z0-9_-]{20,64})$/', $text, $m)) {
            $say($this->connect->claim($m[1], $chat));
        } elseif (preg_match('/^\/stop(?:@\w+)?$/', $text)) {
            $links = TelegramLink::active()->where('chat_id', $chatId)->get();
            // In a group, only its admins or the shop's owner and managers may stop it for everyone
            if (($chat['type'] ?? '') !== 'private' && $links->isNotEmpty() && ! $this->mayStopGroup($chatId, (string) ($message['from']['id'] ?? ''), $links)) {
                $say('Only the group\'s admins, or the shop\'s owner or a manager, can stop iruali messages here.');

                return;
            }
            $links->each->stop('stopped');
            $say($links->isEmpty()
                ? 'This chat is not connected to iruali.'
                : 'Stopped: iruali will not send messages here any more. You can connect again on iruali at any time.');
        } elseif (preg_match('/^\/waiting(?:@\w+)?$/', $text) && ($staff = $this->actions->teamMember($chatId, (string) ($chat['type'] ?? ''))) !== null) {
            // The admin inbox, in the person's own chat: what is waiting, and a message with buttons for each thing
            foreach (app(TeamWaiting::class)->cards($staff) as $card) {
                $this->telegram->send($chatId, $card['text'], false, $card['buttons'], $card['photo'] ?? null);
            }
        } elseif (preg_match('/^\/(order|customer|shop|week|month|late|lowstock|tell)(?:@\w+)?(?:\s+(.*))?$/su', $text, $m) && ($staff = $this->actions->teamMember($chatId, (string) ($chat['type'] ?? ''))) !== null) {
            // The team's own tools, answered only in a staff member's own chat (TeamTools)
            $say(app(TeamTools::class)->answer($m[1], (string) ($m[2] ?? ''), $staff));
        } elseif (preg_match('/^\/(myorders|track|mypay|myshare)(?:@\w+)?(?:\s+(.*))?$/su', $text, $m) && ($customer = app(CustomerTools::class)->customer($chatId)) !== null) {
            // A customer's own orders, in the chat they connected; a person shops linked in their records sees that too
            $say(match ($m[1]) {
                'track' => app(CustomerTools::class)->track($customer, (string) ($m[2] ?? '')),
                'mypay', 'myshare' => app(\App\Business\Services\AccountLinks::class)->summary($customer),
                default => app(CustomerTools::class)->orders($customer),
            });
        } elseif (preg_match('/^\/(bought|sold|paidworker|paid|gotpaid|expense|count|newtrip|tripexpense|catch|settle|processed)(?:@\w+)?$/', $text, $m) && ($chat['type'] ?? '') === 'private'
            && ($cards = app(BusinessFlows::class)->start($m[1], $chatId, (string) ($message['from']['id'] ?? $chatId), TelegramLink::active()->where('chat_id', $chatId)->with(['user.roles', 'shop'])->get())) !== null) {
            // A guided Business tools entry, in a person's own chat only
            foreach ($cards as $card) {
                $this->telegram->send($chatId, $card['text'], false, $card['buttons']);
            }
        } elseif (preg_match('/^\/(stock|items|owed|owe|business|trips|holiday|preorders)(?:@\w+)?(?:\s+(.*))?$/su', $text, $m)
            && ($cards = app(ShopTools::class)->command($m[1], (string) ($m[2] ?? ''), $links = TelegramLink::active()->where('chat_id', $chatId)->with(['user.roles', 'shop'])->get(), (string) ($message['from']['id'] ?? $chatId))) !== null) {
            // A shop's own tools. A message that can be replied to (a product's stock) is kept in the log with what it is about
            $link = $links->first(fn (TelegramLink $l) => in_array($l->scope, TelegramLink::SHOP_SCOPES, true));
            foreach ($cards as $card) {
                $card['card'] !== null && $link
                    ? $this->sender->deliver($link, 'tools', $card['text'], $card['buttons'], 1, $card['card'])
                    : $this->telegram->send($chatId, $card['text'], false, $card['buttons']);
            }
        } elseif (preg_match('/^\/(orders|mine|today|help)(?:@\w+)?$/', $text, $m)
            && ($reply = $this->actions->command($m[1] === 'mine' ? 'orders' : $m[1], TelegramLink::active()->where('chat_id', $chatId)->with(['user.roles', 'shop'])->get())) !== null) {
            $say($reply);
        } elseif ($text !== '' && ($links = TelegramLink::active()->where('chat_id', $chatId)->with(['user.roles', 'shop'])->get())->isNotEmpty()) {
            // A connected chat: never told to connect. A command that is not for it says so, with what it can do
            if (($chat['type'] ?? '') === 'private' || str_starts_with($text, '/')) {
                $say($this->actions->notForThisChat($text, $links));
            }
        } elseif (($chat['type'] ?? '') === 'private' && $text !== '') {
            $say('This is the iruali notifications bot. Connect it from your account on iruali ("Connect Telegram"). Send /stop to stop messages.');
        }
    }

    /**
     * A button under a message was pressed: done as the person who pressed it (TelegramActions), they
     * are told the result, and a finished button is taken off the message.
     *
     * @param  array<string, mixed>  $query
     */
    protected function pressed(array $query): void
    {
        $from = (string) ($query['from']['id'] ?? '');
        // A chat pressing buttons too fast is not answered (thirty presses a minute)
        if (! \Illuminate\Support\Facades\RateLimiter::attempt('telegram-press:'.$from, 30, fn () => true, 60)) {
            return;
        }
        // A guided entry's buttons: the old buttons go, the next question comes as a new message
        if (str_starts_with((string) ($query['data'] ?? ''), 'bf:') && isset($query['message']['chat']['id'])) {
            $chatId = (string) $query['message']['chat']['id'];
            $this->telegram->call('answerCallbackQuery', ['callback_query_id' => (string) ($query['id'] ?? '')]);
            if (isset($query['message']['message_id'])) {
                $this->telegram->call('editMessageReplyMarkup', ['chat_id' => $chatId, 'message_id' => $query['message']['message_id'], 'reply_markup' => ['inline_keyboard' => []]]);
            }
            foreach (app(BusinessFlows::class)->press($chatId, $from, (string) $query['data']) as $card) {
                $this->telegram->send($chatId, $card['text'], false, $card['buttons']);
            }

            return;
        }
        $result = $this->actions->press((string) ($query['data'] ?? ''), $from);
        [$answer, $done] = $result;
        $next = $result[2] ?? null;
        $this->telegram->call('answerCallbackQuery', ['callback_query_id' => (string) ($query['id'] ?? ''), 'text' => mb_substr($answer, 0, 190), 'show_alert' => ! $done && $next === null]);

        $chatId = $query['message']['chat']['id'] ?? null;
        $messageId = $query['message']['message_id'] ?? null;
        if ($chatId === null || $messageId === null) {
            return;
        }
        if ($next !== null) {
            // A "Yes?" step, the reasons to pick from, the buttons put back, or the next step
            $this->telegram->call('editMessageReplyMarkup', ['chat_id' => (string) $chatId, 'message_id' => $messageId, 'reply_markup' => Telegram::keyboard($next)]);
            if ($done || str_contains($answer, '(by ')) {
                $this->telegram->send((string) $chatId, $answer);
            }
        } elseif ($done) {
            $this->telegram->call('editMessageReplyMarkup', ['chat_id' => (string) $chatId, 'message_id' => $messageId, 'reply_markup' => ['inline_keyboard' => []]]);
            $this->telegram->send((string) $chatId, $answer);
            // Just sent: the tracking number or the boat can be given by replying to the next message
            if (preg_match('/^ship:(\d+)$/', (string) ($query['data'] ?? ''), $m) && str_contains($answer, 'is marked as sent')
                && ($link = TelegramLink::active()->where('chat_id', (string) $chatId)->whereIn('scope', TelegramLink::SHOP_SCOPES)->first())) {
                $this->sender->deliver($link, 'tools', 'Reply to this message with the tracking number, or the boat or flight it is on, and the customer will see it. (Skip it if there is none.)', [], 1, 'track:'.$m[1]);
            }
        }
    }

    /**
     * Whether this Telegram account may stop a group's iruali messages: an admin of the group (Telegram
     * says so), or someone connected as the shop's owner or as its staff with the Telegram settings.
     *
     * @param  \Illuminate\Support\Collection<int, TelegramLink>  $links  the group's connections
     */
    protected function mayStopGroup(string $chatId, string $from, \Illuminate\Support\Collection $links): bool
    {
        if ($from === '') {
            return false;
        }
        $member = $this->telegram->call('getChatMember', ['chat_id' => $chatId, 'user_id' => $from]);
        if ($member['ok'] && in_array($member['result']['status'] ?? '', ['creator', 'administrator'], true)) {
            return true;
        }
        foreach ($links->pluck('shop_id')->filter()->unique() as $shopId) {
            if ($this->actions->shopActor($from, (int) $shopId, 'seller.settings.telegram') !== null) {
                return true;
            }
        }

        return false;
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
