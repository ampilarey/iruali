<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\TelegramConnectCode;
use App\Models\TelegramLink;
use App\Services\Telegram;
use App\Services\Telegram\TelegramConnect;
use App\Services\Telegram\TelegramInbox;
use App\Services\Telegram\TelegramSender;
use App\Support\TeamAlerts;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Admin → My alerts (every staff role): a staff member connects their own Telegram and chooses
 * which of the team alerts their role may get arrive there (docs/TELEGRAM_PLAN.md, step 1b).
 */
class MyAlertsController extends Controller
{
    public function index(Request $request)
    {
        return view('admin.alerts.mine', [
            'configured' => Telegram::configured(),
            'link' => $this->link($request),
            'allowed' => TelegramLink::teamEventsFor($request->user()),
            'events' => TeamAlerts::EVENTS,
            'pending' => $this->pending($request),
        ]);
    }

    public function connect(Request $request, TelegramConnect $connect)
    {
        $started = $connect->start($request->user(), TelegramLink::TEAM);
        if (! $started['url']) {
            return back()->with('error', 'Telegram is not available right now. Please try again later.');
        }
        $request->session()->put('telegram_connect_team', ['code' => $started['code']->id, 'url' => $started['url'], 'to' => 'me']);

        return redirect()->route('admin.my-alerts');
    }

    public function status(Request $request, TelegramInbox $inbox)
    {
        $pending = $this->pending($request);
        if (! $pending) {
            return response()->json(['connected' => true]);
        }
        $inbox->poll();
        $connected = TelegramConnectCode::whereKey($pending['code'])->whereNotNull('used_at')->exists();
        if ($connected) {
            $request->session()->forget('telegram_connect_team');
            $request->session()->flash('success', 'Telegram is connected.');
        }

        return response()->json(['connected' => $connected]);
    }

    public function update(Request $request)
    {
        $link = $this->link($request);
        abort_unless($link !== null, 404);
        $allowed = array_keys($link->allowedEvents());
        $data = $request->validate(['events' => ['array'], 'events.*' => [Rule::in($allowed)]]);
        $link->forceFill(['events' => array_values(array_intersect($allowed, $data['events'] ?? []))])->save();

        return redirect()->route('admin.my-alerts')->with('success', 'Saved.');
    }

    public function test(Request $request, TelegramSender $sender)
    {
        $link = $this->link($request);
        abort_unless($link !== null, 404);
        $ok = $sender->deliver($link, 'test', 'iruali: test alert. If you can read this, your team alerts on Telegram work.');

        return back()->with($ok ? 'success' : 'error', $ok ? 'Test message sent.' : 'Telegram did not accept the message. Connect again.');
    }

    public function destroy(Request $request)
    {
        $this->link($request)?->stop('disconnected');

        return redirect()->route('admin.my-alerts')->with('success', 'Disconnected.');
    }

    protected function link(Request $request): ?TelegramLink
    {
        return TelegramLink::active()->where('user_id', $request->user()->id)->where('scope', TelegramLink::TEAM)->first();
    }

    /** @return array{code: int, url: string, to: string}|null */
    protected function pending(Request $request): ?array
    {
        $pending = $request->session()->get('telegram_connect_team');
        if (! is_array($pending) || ! isset($pending['code'], $pending['url'], $pending['to'])) {
            return null;
        }
        $open = TelegramConnectCode::whereKey($pending['code'])->where('user_id', $request->user()->id)->whereNull('used_at')->where('expires_at', '>', now())->exists();
        if (! $open) {
            $request->session()->forget('telegram_connect_team');

            return null;
        }

        return $pending;
    }
}
