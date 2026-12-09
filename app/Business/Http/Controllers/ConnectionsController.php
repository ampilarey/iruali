<?php

namespace App\Business\Http\Controllers;

use App\Business\Billing\BusinessAccess;
use App\Business\Models\Account;
use App\Business\Models\Doc;
use App\Business\Models\InboxItem;
use App\Business\Models\Item;
use App\Business\Models\ItemMap;
use App\Business\Models\Link;
use App\Business\Models\Party;
use App\Business\Models\Setting;
use App\Business\Services\BooksException;
use App\Business\Services\ConnectionService;
use App\Business\Support\BusinessContext;
use App\Support\BusinessInvites;
use App\Support\CurrentShop;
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
            'links' => $links->map(function (Link $link) use ($connections) {
                $balances = $connections->balances($link);

                return ['link' => $link, 'balances' => $balances, 'differs' => $connections->differences($link, $balances)];
            }),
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

    public function inbox(ConnectionService $connections): View
    {
        $this->settings();
        $items = InboxItem::query()->with('fromShop')->latest('id')->paginate(20);
        $bills = $items->getCollection()->where('kind', 'bill');

        return view('seller.business.connections.inbox', [
            'items' => $items,
            'myItems' => Item::query()->active()->orderBy('name')->get(),
            'accounts' => $this->moneyAccounts(),
            'canBuy' => BusinessAccess::on($this->shop(), 'buying'),
            'canSell' => BusinessAccess::on($this->shop(), 'selling'),
            // The item each seller's line was matched to last time, picked already
            'remembered' => ItemMap::query()->whereIn('from_shop_id', $bills->pluck('from_shop_id')->unique())->get()
                ->mapWithKeys(fn (ItemMap $map) => [$map->from_shop_id.'|'.$map->their_item => (int) $map->item_id]),
            // What a confirmed bill became here, for the note when the seller voided it afterwards
            'results' => Doc::query()->whereIn('id', $bills->where('status', 'confirmed')->pluck('result_id')->filter())->pluck('number', 'id'),
            // Cancelled by the sender after it was confirmed here, and still standing here: void it too
            'stands' => $items->getCollection()->where('status', 'confirmed')->filter(fn (InboxItem $item) => $item->withdrawn_at !== null)->mapWithKeys(fn (InboxItem $item) => [$item->id => $connections->resultStands($item)]),
            'same' => $items->getCollection()->where('kind', 'payment')->mapWithKeys(fn (InboxItem $item) => [$item->id => $connections->samePayment($item)])->filter(),
        ]);
    }

    public function confirm(Request $request, int $inbox, ConnectionService $connections): RedirectResponse
    {
        $this->settings();
        $row = InboxItem::query()->findOrFail($inbox);
        $data = $request->validate(['items' => ['nullable', 'array'], 'items.*' => ['nullable', 'integer'], 'account_id' => ['nullable', 'integer'], 'again' => ['nullable', 'boolean'], 'existing_id' => ['nullable', 'integer']]);
        try {
            if ($row->kind === 'bill') {
                abort_unless(BusinessAccess::on($this->shop(), 'buying'), 403);
                // Only the lines the form sent: a line left out takes the item matched last time
                $items = array_map(fn ($id) => $id ? (int) $id : null, (array) ($data['items'] ?? []));
                $connections->confirmBill($row, $items, $request->user());
            } elseif (! empty($data['existing_id'])) {
                $connections->alreadyRecorded($row, (int) $data['existing_id']);
            } else {
                // Money they paid this shop is selling's; money this shop paid them is buying's
                $feature = ($row->payload['direction'] ?? '') === 'out' ? 'selling' : 'buying';
                if (! BusinessAccess::on($this->shop(), $feature)) {
                    return back()->withErrors(['inbox' => $feature === 'selling' ? __('Selling on invoice is not on for your shop: this payment cannot be added yet.') : __('Buying is not on for your shop: this payment cannot be added yet.')]);
                }
                $connections->confirmPayment($row, Account::query()->where('is_money', true)->findOrFail($data['account_id'] ?? 0), $request->user(), (bool) ($data['again'] ?? false));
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
        try {
            $conversation = $connections->question(InboxItem::query()->findOrFail($inbox), $data['note'], $request->user());
        } catch (BooksException $e) {
            return back()->withErrors(['inbox' => $e->getMessage()]);
        }

        return $conversation !== null
            ? redirect()->route('messages.show', $conversation)->with('success', __('Questioned. Talk it over with them here.'))
            : back()->with('success', __('Marked as questioned.'));
    }

    /** The invitation, opened by the other business (signed in as its own shop). */
    public function showInvite(Request $request, string $code): View
    {
        $found = BusinessInvites::find($code);
        $from = $found ? \App\Models\User::query()->find($found['shop_id']) : null;
        $user = $request->user();
        $choices = ['setUp' => true, 'people' => collect(), 'suggested' => null];
        if ($from !== null && $user !== null && $user->isSeller() && (int) $user->getKey() !== (int) $from->getKey()) {
            // The shop keeps the inviter as one of its own people, or as a new one
            $choices = BusinessContext::for($user, function () use ($from) {
                $people = Party::query()->active()->where('is_worker', false)
                    ->whereNotIn('id', Link::query()->where('status', 'linked')->select('party_id'))->orderBy('name')->get();

                return [
                    'setUp' => Setting::current() !== null,
                    'people' => $people,
                    'suggested' => $people->first(fn (Party $party) => mb_strtolower(trim($party->name)) === mb_strtolower(trim($from->shopName())))?->id,
                ];
            });
        }

        return view('seller.business.connections.accept', ['code' => $code, 'from' => $from, 'kinds' => (array) config('business.kinds')] + $choices);
    }

    /** Accepting works for any approved shop: trade connections are free, and switched on by accepting. */
    public function accept(Request $request, string $code, ConnectionService $connections): RedirectResponse
    {
        $data = $request->validate(['party_id' => ['nullable', 'integer'], 'kind' => ['nullable', 'string', 'max:20']]);
        $setUp = BusinessContext::for($this->shop(), fn () => Setting::current() !== null);
        // Setting Business tools up is the owner's (config/shop_staff.php owner_only)
        if (! $setUp && CurrentShop::isStaff()) {
            return back()->withErrors(['link' => __('Your shop\'s owner needs to set up Business tools first.')]);
        }
        try {
            $connections->accept($this->shop(), $code, ! empty($data['party_id']) ? (int) $data['party_id'] : null, $setUp ? null : ($data['kind'] ?? null));
        } catch (BooksException $e) {
            return back()->withErrors(['link' => $e->getMessage()]);
        }

        return redirect()->route('seller.business.connections.index')->with('success', __('Linked. Their invoices to you arrive in your inbox.'));
    }
}
