<?php

namespace App\Http\Controllers\Seller;

use App\Http\Controllers\Controller;
use App\Models\TelegramConnectCode;
use App\Models\TelegramLink;
use App\Services\Telegram;
use App\Services\Telegram\TelegramConnect;
use App\Services\Telegram\TelegramInbox;
use App\Services\Telegram\TelegramSender;
use App\Support\Audit;
use App\Support\CurrentShop;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Seller Centre → Settings → Telegram (docs/TELEGRAM_PLAN.md): the shop's notifications on Telegram.
 * The owner connects their own chat and the shop's group and sees every chat of the shop; a staff
 * member (manager, packer) connects their own chat and sees only that one.
 */
class TelegramController extends Controller
{
    public function index(Request $request)
    {
        $shop = CurrentShop::get();
        $links = TelegramLink::active()->where('shop_id', $shop->id)->whereIn('scope', TelegramLink::SHOP_SCOPES)
            ->when(CurrentShop::isStaff(), fn ($q) => $q->where('user_id', $request->user()->id)->where('scope', TelegramLink::SHOP_STAFF))
            ->with('user')->orderBy('id')->get()
            // A staff member removed from the shop gets nothing (TelegramLink::wants()); their chat is not listed
            ->reject(fn (TelegramLink $link) => $link->scope === TelegramLink::SHOP_STAFF && $link->staffRole() === null)->values();

        return view('seller.settings.telegram', [
            'shop' => $shop,
            'configured' => Telegram::configured(),
            'isOwner' => ! CurrentShop::isStaff(),
            'links' => $links,
            'mine' => $links->first(fn (TelegramLink $l) => $l->user_id === $request->user()->id && $l->scope !== TelegramLink::SHOP_GROUP),
            'pending' => $this->pending($request),
            'events' => (array) config('telegram.shop_events'),
        ]);
    }

    /** A one-time link that opens the iruali bot: for the person's own chat, or (owner) to add it to a group. */
    public function connect(Request $request, TelegramConnect $connect)
    {
        $data = $request->validate(['to' => ['required', Rule::in(['me', 'group'])]]);
        $shop = CurrentShop::get();
        abort_if($data['to'] === 'group' && CurrentShop::isStaff(), 403);
        $scope = $data['to'] === 'group' ? TelegramLink::SHOP_GROUP : (CurrentShop::isStaff() ? TelegramLink::SHOP_STAFF : TelegramLink::SHOP_OWNER);

        $started = $connect->start($request->user(), $scope, $shop);
        if (! $started['url']) {
            return back()->with('error', __('Telegram is not available right now. Please try again later.'));
        }
        $request->session()->put('telegram_connect', ['code' => $started['code']->id, 'url' => $started['url'], 'to' => $data['to']]);

        return redirect()->route('seller.settings.telegram');
    }

    /** Asked by the page while someone is connecting: has their code been used yet? */
    public function status(Request $request, TelegramInbox $inbox)
    {
        $pending = $this->pending($request);
        if (! $pending) {
            return response()->json(['connected' => true]);
        }
        $inbox->poll();
        $connected = TelegramConnectCode::whereKey($pending['code'])->whereNotNull('used_at')->exists();
        if ($connected) {
            $request->session()->forget('telegram_connect');
            $request->session()->flash('success', __('Telegram is connected.'));
        }

        return response()->json(['connected' => $connected]);
    }

    /** Which events a chat gets. */
    public function update(Request $request, TelegramLink $link)
    {
        $this->authorizeLink($request, $link);
        $allowed = array_keys($link->allowedEvents());
        $data = $request->validate(['events' => ['array'], 'events.*' => [Rule::in($allowed)]]);
        $link->forceFill(['events' => array_values(array_intersect($allowed, $data['events'] ?? []))])->save();

        return redirect()->route('seller.settings.telegram')->with('success', __('Saved.'));
    }

    public function test(Request $request, TelegramLink $link, TelegramSender $sender)
    {
        $this->authorizeLink($request, $link);
        $ok = $sender->deliver($link, 'test', 'iruali: test message for '.CurrentShop::get()->shopName().'. If you can read this, Telegram notifications work.');

        return back()->with($ok ? 'success' : 'error', $ok ? __('Test message sent.') : __('Telegram did not accept the message. Connect the chat again.'));
    }

    public function destroy(Request $request, TelegramLink $link)
    {
        $this->authorizeLink($request, $link);
        $link->stop('disconnected');
        Audit::record('telegram.disconnected', $link->shop, ['scope' => $link->scope, 'chat' => $link->chat_title, 'by' => $request->user()->id]);

        return redirect()->route('seller.settings.telegram')->with('success', __('Disconnected.'));
    }

    /** The owner: any chat of the shop. Staff: their own chat only. */
    protected function authorizeLink(Request $request, TelegramLink $link): void
    {
        abort_unless($link->active && (int) $link->shop_id === CurrentShop::id() && in_array($link->scope, TelegramLink::SHOP_SCOPES, true), 404);
        // (404, as for another shop's chat: staff are not shown the other chats of the shop)
        abort_if(CurrentShop::isStaff() && ((int) $link->user_id !== (int) $request->user()->id || $link->scope !== TelegramLink::SHOP_STAFF), 404);
    }

    /**
     * The connect link this person asked for and has not used yet.
     *
     * @return array{code: int, url: string, to: string}|null
     */
    protected function pending(Request $request): ?array
    {
        $pending = $request->session()->get('telegram_connect');
        if (! is_array($pending) || ! isset($pending['code'], $pending['url'], $pending['to'])) {
            return null;
        }
        $open = TelegramConnectCode::whereKey($pending['code'])->where('user_id', $request->user()->id)->whereNull('used_at')->where('expires_at', '>', now())->exists();
        if (! $open) {
            $request->session()->forget('telegram_connect');

            return null;
        }

        return $pending;
    }
}
