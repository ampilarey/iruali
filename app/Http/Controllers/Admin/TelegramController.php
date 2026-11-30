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

        Setting::set(['telegram_bot_token' => Crypt::encryptString($data['bot_token']), 'telegram_update_offset' => '']);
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

        return redirect()->route('admin.telegram')->with('success', 'Connected to @'.$check['username'].'. Shops and customers can now connect their Telegram.');
    }

    /** Remove the token saved here (the .env one, if any, is used again). Connected chats stay listed. */
    public function removeBot(Telegram $telegram)
    {
        $telegram->usePolling(); // Telegram stops calling the site
        Setting::set(['telegram_bot_token' => '', 'telegram_update_offset' => '']);
        Cache::forget('telegram.bot_username');
        Audit::record('settings.telegram_bot', null, ['action' => 'removed']);

        return redirect()->route('admin.telegram')->with('success', 'The bot token was removed.');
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
            if (! $telegram->useWebhook()) {
                return back()->with('error', 'Telegram could not be told to call this site. It stays on checking every minute.');
            }
        } else {
            $telegram->usePolling();
        }
        Cache::forget('telegram.webhook_checked');
        Audit::record('settings.telegram_bot', null, ['action' => 'delivery', 'delivery' => $data['mode']]);

        return redirect()->route('admin.telegram')->with('success', $data['mode'] === 'webhook' ? 'Instant delivery is on.' : 'The site now checks Telegram every minute.');
    }
}
