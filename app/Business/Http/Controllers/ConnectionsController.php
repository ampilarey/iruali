<?php

namespace App\Business\Http\Controllers;

use App\Business\Billing\BusinessAccess;
use App\Business\Models\Account;
use App\Business\Models\InboxItem;
use App\Business\Models\Item;
use App\Business\Models\Link;
use App\Business\Models\Party;
use App\Business\Services\BooksException;
use App\Business\Services\ConnectionService;
use App\Support\BusinessInvites;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Business tools → Trade connections (docs/BUSINESS_TOOLS_BUILD.md, part 12). */
class ConnectionsController extends BusinessController
{
    public function index(ConnectionService $connections): View
    {
        $this->settings();
        $links = Link::query()->with(['party', 'otherShop'])->where('status', '!=', 'invited')->latest('linked_at')->get();

        return view('seller.business.connections.index', [
            'links' => $links->map(fn (Link $link) => ['link' => $link, 'balances' => $connections->balances($link)]),
            'invited' => Link::query()->with('party')->where('status', 'invited')->get(),
            'people' => Party::query()->active()->where(fn ($q) => $q->where('is_supplier', true)->orWhere('is_customer', true))
                ->whereNotIn('id', Link::query()->where('status', 'linked')->select('party_id'))->orderBy('name')->get(),
            'inviteUrl' => session('invite_url'),
        ]);
    }

    public function invite(Request $request, ConnectionService $connections): RedirectResponse
    {
        $this->settings();
        $data = $request->validate(['party_id' => ['required', 'integer'], 'phone' => ['nullable', 'string', 'max:20']]);
        try {
            $code = $connections->invite(Party::query()->findOrFail($data['party_id']));
        } catch (BooksException $e) {
            return back()->withErrors(['link' => $e->getMessage()]);
        }
        $url = route('business.connect', $code);
        // By phone: the invitation goes by SMS through iruali's SMS service and its limits
        if (! empty($data['phone'])) {
            $text = \App\Support\SmsTypes::render('business_trade_invite', ['shop' => $this->shop()->shopName(), 'url' => $url]);
            $result = $text->text === '' ? null : app(\App\Services\Sms\SmsManager::class)->send($data['phone'], $text);
            if ($result === null || ! $result->success) {
                return back()->with('invite_url', $url)->withErrors(['link' => __('The SMS could not be sent. Send them the link yourself.')]);
            }

            return back()->with('invite_url', $url)->with('success', __('Invitation sent by SMS.'));
        }

        return back()->with('invite_url', $url)->with('success', __('Send them this link. They open it signed in as their own shop.'));
    }

    public function end(int $link, ConnectionService $connections): RedirectResponse
    {
        $this->settings();
        $connections->end(Link::query()->findOrFail($link));

        return back()->with('success', __('The connection is ended. Your records stay as they are.'));
    }

    public function inbox(): View
    {
        $this->settings();

        return view('seller.business.connections.inbox', [
            'items' => InboxItem::query()->with('fromShop')->latest('id')->paginate(20),
            'myItems' => Item::query()->active()->orderBy('name')->get(),
            'accounts' => $this->moneyAccounts(),
            'canBuy' => BusinessAccess::on($this->shop(), 'buying'),
        ]);
    }

    public function confirm(Request $request, int $inbox, ConnectionService $connections): RedirectResponse
    {
        $this->settings();
        $row = InboxItem::query()->findOrFail($inbox);
        $data = $request->validate(['items' => ['nullable', 'array'], 'items.*' => ['nullable', 'integer'], 'account_id' => ['nullable', 'integer']]);
        try {
            if ($row->kind === 'bill') {
                abort_unless(BusinessAccess::on($this->shop(), 'buying'), 403);
                $items = array_map(fn ($id) => $id ? (int) $id : null, (array) ($data['items'] ?? []));
                $connections->confirmBill($row, $items, $request->user());
            } else {
                $connections->confirmPayment($row, Account::query()->where('is_money', true)->findOrFail($data['account_id'] ?? 0), $request->user());
            }
        } catch (BooksException $e) {
            return back()->withErrors(['inbox' => $e->getMessage()]);
        }

        return back()->with('success', __('Confirmed and added to your books.'));
    }

    public function question(Request $request, int $inbox, ConnectionService $connections): RedirectResponse
    {
        $this->settings();
        $data = $request->validate(['note' => ['required', 'string', 'max:500']]);
        $conversation = $connections->question(InboxItem::query()->findOrFail($inbox), $data['note'], $request->user());

        return $conversation !== null
            ? redirect()->route('messages.show', $conversation)->with('success', __('Questioned. Talk it over with them here.'))
            : back()->with('success', __('Marked as questioned.'));
    }

    /** The invitation, opened by the other business (signed in as its own shop). */
    public function showInvite(string $code): View
    {
        $found = BusinessInvites::find($code);
        $from = $found ? \App\Models\User::query()->find($found['shop_id']) : null;

        return view('seller.business.connections.accept', ['code' => $code, 'from' => $from]);
    }

    public function accept(Request $request, string $code, ConnectionService $connections): RedirectResponse
    {
        try {
            $connections->accept($this->shop(), $code);
        } catch (BooksException $e) {
            return back()->withErrors(['link' => $e->getMessage()]);
        }

        return redirect()->route('seller.business.connections.index')->with('success', __('Linked. Their invoices to you arrive in your inbox.'));
    }
}
