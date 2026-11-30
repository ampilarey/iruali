<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\TelegramLink;
use App\Models\TelegramMessage;
use App\Models\User;
use App\Services\Telegram;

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
            'shops' => $shops,
            'connectedShops' => $shops->filter(fn ($row) => $row['links']->isNotEmpty())->count(),
            'customers' => TelegramLink::active()->where('scope', TelegramLink::CUSTOMER)->count(),
            'messages' => TelegramMessage::with('link.shop')->latest('id')->paginate(50),
            'failedToday' => TelegramMessage::where('status', 'failed')->where('created_at', '>=', now()->subDay())->count(),
        ]);
    }
}
