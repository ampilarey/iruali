<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\TelegramLink;
use App\Models\TelegramMessage;
use App\Models\User;
use App\Services\Telegram;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

/**
 * Admin → Telegram (docs/TELEGRAM_PLAN.md): which shops have Telegram connected and when a message
 * last reached them, how many customers connected, and the log of what was sent.
 */
class TelegramController extends Controller
{
    public function index()
    {
        $links = TelegramLink::active()->whereIn('scope', TelegramLink::SHOP_SCOPES)->with('user')->orderBy('id')->get()->groupBy('shop_id');
        $shops = User::where('is_seller', true)->where('seller_approved', true)->orderBy('business_name')->get(['id', 'name', 'business_name'])
            ->map(fn (User $shop) => ['shop' => $shop, 'links' => $links->get($shop->id, collect())]);

        return view('admin.telegram.index', [
            'configured' => Telegram::configured(),
            'savedInAdmin' => Telegram::savedInAdmin(),
            'mode' => Telegram::mode(),
            'botUsername' => app(Telegram::class)->botUsername(),
            'shops' => $shops,
            'connectedShops' => $shops->filter(fn ($row) => $row['links']->isNotEmpty())->count(),
            'customers' => TelegramLink::active()->where('scope', TelegramLink::CUSTOMER)->count(),
            'messages' => TelegramMessage::with('link.shop')->latest('id')->paginate(50),
            'failedToday' => TelegramMessage::where('status', 'failed')->where('created_at', '>=', now()->subDay())->count(),
            'takenBy' => (string) Setting::get('telegram_taken_by'),
            'fellBack' => (string) Setting::get('telegram_webhook_fallback_at') !== '',
        ]);
    }

    /**
     * The bot's token from @BotFather, typed here instead of into the server's .env. Checked with
     * Telegram first, kept encrypted, never shown again, and never written to the audit log.
     */
    public function saveBot(Request $request, Telegram $telegram)
    {
        $data = $request->validate(
            ['bot_token' => ['required', 'string', 'regex:/^\d{6,12}:[A-Za-z0-9_-]{30,60}$/']],
            ['bot_token.regex' => 'That does not look like a bot token. Copy the whole line BotFather gave you, like 123456789:AA…']
        );
        $check = $telegram->check($data['bot_token']);
        if (! $check['ok']) {
            return back()->withErrors(['bot_token' => 'Telegram did not accept this token: '.$check['error']]);
        }

        // The same bot on another site (test.iruali.mv and iruali.mv): Telegram sends its messages and button
        // presses to one site only, so taking it would break the other one. Only when the admin says so.
        $elsewhere = $this->webhookOf($data['bot_token']);
        if ($elsewhere !== null && ! $request->boolean('take_over')) {
            return back()->withErrors(['bot_token' => 'This bot is already used by '.parse_url($elsewhere, PHP_URL_HOST).'. Each site needs its own bot: make a new one with @BotFather for this site. To move this bot here anyway (it stops working there), tick "Move it here" and save again.'])
                ->with('telegram_take_over', true);
        }

        $before = self::botId(Telegram::token());
        Setting::set(['telegram_bot_token' => Crypt::encryptString($data['bot_token']), 'telegram_update_offset' => '', 'telegram_taken_by' => '', 'telegram_webhook_fallback_at' => '']);
        $reconnect = $this->botChanged($before);
        Cache::put('telegram.bot_username', $check['username'], now()->addDay());
        Cache::forget('telegram.recent_chats');
        // Instant delivery when Telegram can call the site; otherwise the site asks every minute
        Setting::set(['telegram_mode' => 'poll', 'telegram_webhook_secret' => '']);
        $instant = $telegram->useWebhook();
        $telegram->call('setMyCommands', ['commands' => [
            ['command' => 'orders', 'description' => 'Orders waiting to be packed or sent'],
            ['command' => 'today', 'description' => 'Today\'s orders and sales'],
            ['command' => 'help', 'description' => 'What this bot can do'],
            ['command' => 'stop', 'description' => 'Stop messages in this chat'],
        ]]);
        Audit::record('settings.telegram_bot', null, ['bot' => '@'.$check['username'], 'action' => 'saved', 'delivery' => $instant ? 'webhook' : 'poll']);

        return redirect()->route('admin.telegram')->with('success', 'Connected to @'.$check['username'].'. Shops and customers can now connect their Telegram.'
            .($reconnect ? ' '.$reconnect.' '.($reconnect === 1 ? 'chat was' : 'chats were').' connected to the old bot: they need to connect again (a new bot cannot write to them).' : ''));
    }

    /** The bot's own number: the part of its token before the colon. */
    public static function botId(?string $token): ?string
    {
        return $token !== null && str_contains($token, ':') ? strtok($token, ':') : null;
    }

    /**
     * Another bot now sends the messages: the chats connected to the old one cannot be written to by it,
     * so they are switched off quietly (no "Telegram stopped" emails) and connect again. Returns how many.
     */
    protected function botChanged(?string $before): int
    {
        $after = self::botId(Telegram::token());
        if ($before === null || $after === null || $before === $after) {
            return 0;
        }
        $links = TelegramLink::active()->get();
        $links->each->stop('bot_changed');
        Setting::set(['telegram_chat_id' => '']); // the team group has to add the new bot too
        Audit::record('settings.telegram_bot', null, ['action' => 'bot_changed', 'chats_disconnected' => $links->count()]);

        return $links->count();
    }

    /** Where Telegram sends this token's updates, when that is not this site. */
    protected function webhookOf(string $token): ?string
    {
        try {
            $url = (string) \Illuminate\Support\Facades\Http::timeout(10)->acceptJson()->get('https://api.telegram.org/bot'.$token.'/getWebhookInfo')->json('result.url');
        } catch (\Throwable) {
            return null;
        }

        return $url !== '' && rtrim($url, '/') !== rtrim(route('telegram.webhook'), '/') ? $url : null;
    }

    /** Remove the token saved here (the .env one, if any, is used again). Connected chats stay listed. */
    public function removeBot(Telegram $telegram)
    {
        $before = self::botId(Telegram::token());
        $telegram->usePolling(); // Telegram stops calling the site
        Setting::set(['telegram_bot_token' => '', 'telegram_update_offset' => '', 'telegram_taken_by' => '', 'telegram_webhook_fallback_at' => '']);
        Cache::forget('telegram.bot_username');
        // The .env token, when there is one, may be another bot
        $reconnect = $this->botChanged($before);
        Audit::record('settings.telegram_bot', null, ['action' => 'removed']);

        return redirect()->route('admin.telegram')->with('success', 'The bot token was removed.'.($reconnect ? ' The bot in the server\'s .env file is another bot: '.$reconnect.' connected '.($reconnect === 1 ? 'chat needs' : 'chats need').' to connect again.' : ''));
    }

    /**
     * How the bot's messages and button presses reach the site: "instant" (Telegram calls the site)
     * or "every minute" (the site asks; works on any host).
     */
    public function delivery(Request $request, Telegram $telegram)
    {
        $data = $request->validate(['mode' => ['required', 'in:webhook,poll']]);
        abort_unless(Telegram::configured(), 404);
        if ($data['mode'] === 'webhook') {
            if (($elsewhere = $telegram->webhookElsewhere()) !== null && ! $request->boolean('take_over')) {
                return back()->with('error', 'This bot is used by '.parse_url($elsewhere, PHP_URL_HOST).'. Give each site its own bot, or save the token again with "Move it here" ticked.');
            }
            if (! $telegram->useWebhook()) {
                return back()->with('error', 'Telegram could not be told to call this site. It stays on checking every minute.');
            }
        } else {
            $telegram->usePolling();
        }
        Cache::forget('telegram.webhook_checked');
        Setting::set(['telegram_webhook_fallback_at' => '', 'telegram_webhook_fallbacks' => '0', 'telegram_webhook_returned_at' => '']);
        Audit::record('settings.telegram_bot', null, ['action' => 'delivery', 'delivery' => $data['mode']]);

        return redirect()->route('admin.telegram')->with('success', $data['mode'] === 'webhook' ? 'Instant delivery is on.' : 'The site now checks Telegram every minute.');
    }
}
