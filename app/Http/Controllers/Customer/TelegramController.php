<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Models\TelegramConnectCode;
use App\Models\TelegramLink;
use App\Services\NotificationService;
use App\Services\Telegram\TelegramConnect;
use App\Services\Telegram\TelegramInbox;
use Illuminate\Http\Request;

/**
 * My Account → Notifications → Telegram: a customer connects their own Telegram chat and gets their
 * order and delivery updates there too (docs/TELEGRAM_PLAN.md).
 */
class TelegramController extends Controller
{
    public function connect(Request $request, TelegramConnect $connect)
    {
        $started = $connect->start($request->user(), TelegramLink::CUSTOMER);
        if (! $started['url']) {
            NotificationService::error(__('Telegram is not available right now. Please try again later.'));

            return redirect()->route('account.notifications');
        }
        $request->session()->put('telegram_connect_customer', ['code' => $started['code']->id, 'url' => $started['url'], 'to' => 'me']);

        return redirect()->route('account.notifications');
    }

    public function status(Request $request, TelegramInbox $inbox)
    {
        $pending = self::pending($request);
        if (! $pending) {
            return response()->json(['connected' => true]);
        }
        $inbox->poll();
        $connected = TelegramConnectCode::whereKey($pending['code'])->whereNotNull('used_at')->exists();
        if ($connected) {
            $request->session()->forget('telegram_connect_customer');
            NotificationService::success(__('Telegram is connected.'));
        }

        return response()->json(['connected' => $connected]);
    }

    public function destroy(Request $request)
    {
        TelegramLink::active()->where('user_id', $request->user()->id)->where('scope', TelegramLink::CUSTOMER)->get()->each->stop('disconnected');
        NotificationService::success(__('Telegram is disconnected.'));

        return redirect()->route('account.notifications');
    }

    /**
     * The connect link this customer asked for and has not used yet.
     *
     * @return array{code: int, url: string, to: string}|null
     */
    public static function pending(Request $request): ?array
    {
        $pending = $request->session()->get('telegram_connect_customer');
        if (! is_array($pending) || ! isset($pending['code'], $pending['url'], $pending['to'])) {
            return null;
        }
        $open = TelegramConnectCode::whereKey($pending['code'])->where('user_id', $request->user()->id)->whereNull('used_at')->where('expires_at', '>', now())->exists();
        if (! $open) {
            $request->session()->forget('telegram_connect_customer');

            return null;
        }

        return $pending;
    }
}
