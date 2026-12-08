<?php

namespace App\Services\Telegram;

use App\Console\Commands\Oversight;
use App\Models\Order;
use App\Models\SellerOrder;
use App\Models\ShopStaff;
use App\Models\TelegramLink;
use App\Models\User;
use App\Services\FulfilmentService;
use App\Support\Audit;
use App\Support\Money;
use App\Support\ShopStaffAccess;
use Illuminate\Support\Collection;

/**
 * What people can do from Telegram (docs/TELEGRAM_PLAN.md, phase 2): the "Start preparing" button
 * under a shop's new order, and the commands /orders, /today and /help. Every action is checked
 * against what the person may do on the website at the moment it runs, and is in the audit log.
 */
class TelegramActions
{
    public function __construct(protected FulfilmentService $fulfilment) {}

    /**
     * A button was pressed. $telegramUserId: who pressed it (in a group, not the group itself).
     * Returns [the short answer shown to them, whether the button is now done and can go, the buttons to
     * show instead (a "Yes?" step or the next step), or null].
     *
     * @return array{0: string, 1: bool, 2?: list<list<array{text: string, data?: string, url?: string}>>|null}
     */
    public function press(string $data, string $telegramUserId): array
    {
        if (TeamDecisions::handles($data)) {
            return app(TeamDecisions::class)->press($data, $telegramUserId);
        }
        if (TeamActions::handles($data)) {
            return app(TeamActions::class)->press($data, $telegramUserId);
        }
        if (CustomerTools::handles($data)) {
            return app(CustomerTools::class)->press($data, $telegramUserId);
        }
        if (ShopTools::handles($data)) {
            return app(ShopTools::class)->press($data, $telegramUserId);
        }
        if (! preg_match('/^(prep|ship):(\d+)$/', $data, $m)) {
            return ['This button no longer works.', true];
        }
        $status = $m[1] === 'prep' ? 'processing' : 'shipped';
        $part = SellerOrder::with('order')->find((int) $m[2]);
        if (! $part || ! $part->order || ! $part->seller_id) {
            return ['This order is no longer there.', true];
        }
        $actor = $this->shopActor($telegramUserId, (int) $part->seller_id, 'seller.orders.status');
        if (! $actor) {
            return ['Connect your own Telegram in the Seller Centre (Settings → Telegram) to use this button.', false];
        }
        if (! in_array($status, $this->fulfilment->nextStatuses($part), true)) {
            if (in_array($part->status, ['cancelled', 'shipped', 'out_for_delivery', 'delivered', 'ready_for_pickup', 'completed'], true) || ($status === 'processing' && $part->status !== 'pending')) {
                return ['This order is already '.str_replace('_', ' ', (string) $part->status).'.', true];
            }

            return [$part->order->mayBeFulfilled() ? 'This order cannot be '.($status === 'processing' ? 'started' : 'marked as sent').' right now. Open it in the Seller Centre.' : 'This order is not paid yet.', false];
        }
        if (! $this->fulfilment->advance($part, $status)) {
            return ['This order cannot be moved on right now. Open it in the Seller Centre.', false];
        }
        // In the audit log as the person who pressed it (nobody is signed in on a call from Telegram)
        Audit::record('order.part_status', $part->order, ['status' => $status, 'source' => 'telegram', 'order_number' => $part->order->order_number])
            ?->forceFill(['user_id' => $actor->id, 'ip' => null, 'user_agent' => 'Telegram'])->save();

        if ($status === 'shipped') {
            return ['Order '.$part->order->order_number.' is marked as sent (by '.$actor->name.'). The customer was told.', true];
        }
        // Started: the next step is offered under the same message (not for a pickup, which is marked ready on the website)
        $part->refresh();
        $next = match (true) {
            in_array('shipped', $this->fulfilment->nextStatuses($part), true) => [[['text' => 'Mark as sent', 'data' => 'ship:'.$part->id], ['text' => 'Open', 'url' => route('seller.orders.show', $part->order)]]],
            // The customer collects it: "Ready for pickup" sends them the code (ShopTools)
            $this->fulfilment->pickupReadiness($part) === 'ok' => [[['text' => 'Ready for pickup', 'data' => 'rdy:'.$part->id], ['text' => 'Open', 'url' => route('seller.orders.show', $part->order)]]],
            default => null,
        };

        return ['Order '.$part->order->order_number.' is now being prepared (by '.$actor->name.').', $next === null, $next];
    }

    /** The iruali staff member whose own chat this is (team commands answer only there, never in a group). */
    public function teamMember(string $chatId, string $chatType): ?User
    {
        if ($chatType !== 'private') {
            return null;
        }
        $user = TelegramLink::active()->where('chat_id', $chatId)->where('scope', TelegramLink::TEAM)->with('user.roles')->first()?->user;

        return $user && $user->isStaff() ? $user : null;
    }

    /**
     * A command typed in a connected chat. Null: not a command this chat can use.
     *
     * @param  Collection<int, TelegramLink>  $links  the chat's active connections
     */
    public function command(string $command, Collection $links): ?string
    {
        $shopLinks = $links->filter(fn (TelegramLink $l) => in_array($l->scope, TelegramLink::SHOP_SCOPES, true) && $this->stillOfShop($l));
        $team = $links->first(fn (TelegramLink $l) => $l->scope === TelegramLink::TEAM && $l->allowedEvents() !== []);

        return match ($command) {
            'orders' => $shopLinks->isEmpty() ? null : $shopLinks->unique('shop_id')->map(fn (TelegramLink $l) => $this->openOrders($l))->implode("\n\n"),
            'today' => $team && $team->wants('daily_summary')
                ? app(Oversight::class)->summary()
                : ($shopLinks->isEmpty() ? null : $shopLinks->unique('shop_id')->map(fn (TelegramLink $l) => $this->shopToday($l))->implode("\n\n")),
            'help' => $this->help($shopLinks->isNotEmpty(), $team !== null, $links->contains(fn (TelegramLink $l) => $l->scope === TelegramLink::CUSTOMER)),
            default => null,
        };
    }

    /** The shop's paid orders still to pack or send, oldest first. */
    protected function openOrders(TelegramLink $link): string
    {
        $parts = SellerOrder::where('seller_id', $link->shop_id)->whereIn('status', ['pending', 'processing'])
            ->whereHas('order', fn ($q) => $q->where('status', '!=', 'cancelled')->shownToShops())
            ->with('order')->orderBy('id')->limit(40)->get()
            ->filter(fn (SellerOrder $part) => $part->order->mayBeFulfilled())->take(15);
        if ($parts->isEmpty()) {
            return 'No orders waiting. Well done.';
        }
        $lines = ['Orders to pack or send ('.$parts->count().'):'];
        foreach ($parts as $part) {
            $lines[] = '• '.$part->order->order_number.': '.($part->status === 'pending' ? 'new' : 'being prepared')
                .($part->order->shipping_city ? ', to '.$part->order->shipping_city : '').', '.$part->created_at->diffForHumans();
        }
        $lines[] = route('seller.orders');

        return implode("\n", $lines);
    }

    /** Today's paid orders and sales for the shop: the owner, the group and managers (not packers). */
    protected function shopToday(TelegramLink $link): string
    {
        if ($link->scope === TelegramLink::SHOP_STAFF && ! ShopStaffAccess::allows((string) $link->staffRole(), 'seller.analytics')) {
            return 'Sales figures are for the shop\'s owner and managers.';
        }
        $from = now('Indian/Maldives')->startOfDay()->utc();
        $parts = SellerOrder::where('seller_id', $link->shop_id)->where('status', '!=', 'cancelled')
            ->whereHas('order', fn ($q) => $q->where('paid_at', '>=', $from))->get();
        $waiting = SellerOrder::where('seller_id', $link->shop_id)->where('status', 'pending')
            ->whereHas('order', fn ($q) => $q->where('status', '!=', 'cancelled')->whereNotNull('paid_at'))->count();

        return ($link->shop?->shopName() ?? 'Your shop').' today ('.now('Indian/Maldives')->format('j M').'): '
            .$parts->count().' paid '.($parts->count() === 1 ? 'order' : 'orders').', '.Money::format((float) $parts->sum('subtotal'))
            .'. Waiting to start: '.$waiting.'.';
    }

    /**
     * The answer in a connected chat to a command it can't use, or to any other text: what it is
     * connected to and the commands it has.
     *
     * @param  Collection<int, TelegramLink>  $links  the chat's active connections
     */
    public function notForThisChat(string $text, Collection $links): string
    {
        $shop = $links->contains(fn (TelegramLink $l) => in_array($l->scope, TelegramLink::SHOP_SCOPES, true) && $this->stillOfShop($l));
        $team = $links->contains(fn (TelegramLink $l) => $l->scope === TelegramLink::TEAM && $l->allowedEvents() !== []);
        $first = match (true) {
            (bool) preg_match('/^\/orders\b/', $text) => '/orders is for shops: it lists their orders to pack or send.',
            (bool) preg_match('/^\/today\b/', $text) => $team ? '/today needs "daily summary" ticked in Admin → My alerts.' : '/today is for shops and for iruali\'s team.',
            str_starts_with($text, '/') => 'The bot does not know '.mb_substr(strtok($text, ' ') ?: $text, 0, 30).'.',
            default => 'This bot only sends iruali notifications: replies here are not read.',
        };

        return $first."\n\n".$this->help($shop, $team, $links->contains(fn (TelegramLink $l) => $l->scope === TelegramLink::CUSTOMER));
    }

    protected function help(bool $shop, bool $team, bool $customer = false): string
    {
        $lines = ['iruali on Telegram:'];
        if ($customer) {
            $lines[] = 'Your order and delivery updates come here, and price drops and back-in-stock news for your wishlist.';
            $lines[] = '/myorders - your latest orders · /track ORD-AB12 - where one order is';
            $lines[] = '/mypay - your pay, shares and bills with shops that linked you in their records';
        }
        if ($shop) {
            $lines[] = '/orders - orders waiting to be packed or sent';
            $lines[] = '/today - today\'s orders and sales';
            $lines[] = '/stock - the stock of your listings, lowest first; reply to a product with its new number (/stock mug to find one). A listing linked to a Business tools item follows that item\'s stock and is changed in Business tools, not here.';
            $lines[] = '/items - Business tools stock (what you really have: goods, raw materials, supplies), lowest first; /items ice to find one. With Business tools stock, the Stock button shows this, and "Listing stock" is /stock.';
            $lines[] = '/owe - Business tools: what you owe each supplier, the overdue first · /owed - who owes you · /business - the business today · /trips - open trips so far';
            $lines[] = 'Business tools entries, step by step: /bought /sold /paid (a supplier) /gotpaid /expense /count /paidworker /newtrip /tripexpense /catch /settle /processed';
            $lines[] = '/preorders - pre-orders waiting for your yes · /holiday on, /holiday off';
            $lines[] = 'Send a product photo here to start a new listing with the listing helper (where it is on for your shop).';
            $lines[] = 'Reply to a customer\'s message or question here to answer it.';
            $lines[] = 'Under a new order, "Start preparing" marks it as being prepared, then "Mark as sent" when it leaves.';
        }
        if ($team) {
            $lines[] = '/today - the day so far across all shops (managers and admins)';
            $lines[] = 'Reply to a "new message" alert to answer as iruali support.';
            $lines[] = '/order ORD-AB12 - an order · /customer 7771234 - a customer · /shop name - a shop';
            $lines[] = '/week, /month - sales · /late - late orders · /lowstock - best sellers running out';
            $lines[] = '/tell shops … - a note to every shop (or /tell Shop Name …)';
            $lines[] = '/waiting - everything waiting for you, each with its buttons (your own chat only)';
            $lines[] = 'Under alerts: approve products, edits and shops, or mark a bank transfer paid (as on the website, for those allowed).';
        }
        $lines[] = 'The buttons at the bottom of this chat do the same as the commands (/menu brings them back).';
        $lines[] = '/stop - stop messages in this chat';

        return implode("\n", $lines);
    }

    /**
     * The person behind a Telegram account, if they may open this Seller Centre page for this shop:
     * they connected their own chat (a group's button works for its members who did), and are the
     * owner or still staff with a role the page is open to.
     */
    public function shopActor(string $telegramUserId, int $shopId, string $routeName): ?User
    {
        $links = TelegramLink::active()->where('chat_id', $telegramUserId)->where('shop_id', $shopId)
            ->whereIn('scope', [TelegramLink::SHOP_OWNER, TelegramLink::SHOP_STAFF])->with('user')->get();
        foreach ($links as $link) {
            if ($link->scope === TelegramLink::SHOP_OWNER && (int) $link->user_id === $shopId) {
                return $link->user;
            }
            $role = $link->scope === TelegramLink::SHOP_STAFF ? $link->staffRole() : null;
            if ($role !== null && ShopStaffAccess::allows($role, $routeName)) {
                return $link->user;
            }
        }

        return null;
    }

    protected function stillOfShop(TelegramLink $link): bool
    {
        return $link->scope !== TelegramLink::SHOP_STAFF || ShopStaff::where('shop_id', $link->shop_id)->where('user_id', $link->user_id)->exists();
    }
}
