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
        Audit::record('settings.telegram_bot', null, ['bot' => '@'.$check['username'], 'action' => 'saved']);

        return redirect()->route('admin.telegram')->with('success', 'Connected to @'.$check['username'].'. Shops and customers can now connect their Telegram.');
    }

    /** Remove the token saved here (the .env one, if any, is used again). Connected chats stay listed. */
    public function removeBot()
    {
        Setting::set(['telegram_bot_token' => '', 'telegram_update_offset' => '']);
        Cache::forget('telegram.bot_username');
        Audit::record('settings.telegram_bot', null, ['action' => 'removed']);

        return redirect()->route('admin.telegram')->with('success', 'The bot token was removed.');
    }
}
