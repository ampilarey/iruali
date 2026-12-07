<?php

namespace App\Services\Telegram;

use App\Console\Commands\AlertLateOrders;
use App\Console\Commands\Oversight;
use App\Models\Order;
use App\Models\Product;
use App\Models\SellerOrder;
use App\Models\TelegramLink;
use App\Models\User;
use App\Support\Audit;
use App\Support\Money;
use App\Support\StaffAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What iruali's team can ask the bot, in their own chat only (never a group: answers hold customers' details):
 * /order, /customer, /shop, /week, /month, /late, /lowstock and /tell. Each answers only someone who may open
 * the same page on the website (config/staff.php); otherwise it says so. Nothing here changes anything, except
 * /tell, which sends a note to shops and is in the audit log.
 */
class TeamTools
{
    /** command => the admin page it needs */
    public const COMMANDS = [
        'order' => 'admin.orders.show', 'customer' => 'admin.customers.show', 'shop' => 'admin.sellers.performance',
        'week' => 'admin.dashboard', 'month' => 'admin.dashboard', 'late' => 'admin.orders', 'lowstock' => 'admin.products',
        'tell' => 'admin.sellers.suspend', // a note to every shop: for those who run the shops (admins and managers)
    ];

    public function __construct(protected TelegramSender $sender) {}

    public function answer(string $command, string $argument, User $staff): string
    {
        if (! isset(self::COMMANDS[$command])) {
            return 'The bot does not know /'.$command.'.';
        }
        if (! StaffAccess::can(self::COMMANDS[$command], $staff)) {
            return '/'.$command.' is for staff who can open that page on the website.';
        }
        $argument = trim($argument);

        return match ($command) {
            'order' => $this->order($argument),
            'customer' => $this->customer($argument),
            'shop' => $this->shop($argument),
            'week' => app(Oversight::class)->summary(now('Indian/Maldives')->subDays(6)->startOfDay()->utc(), 'iruali, the last 7 days:'),
            'month' => app(Oversight::class)->summary(now('Indian/Maldives')->startOfMonth()->utc(), 'iruali in '.now('Indian/Maldives')->format('F').' so far:'),
            'late' => $this->late(),
            'lowstock' => $this->lowStock(),
            'tell' => $this->tell($argument, $staff),
        };
    }

    protected function order(string $number): string
    {
        $number = strtoupper(preg_replace('/[^A-Za-z0-9-]/', '', $number) ?? '');
        if (strlen($number) < 4) {
            return 'Send the order number, or its last 4 or more characters: /order ORD-AB12CD';
        }
        $orders = Order::where('order_number', $number)->get();
        if ($orders->isEmpty()) {
            $orders = Order::where('order_number', 'like', '%'.$number)->latest('id')->limit(4)->get();
        }
        if ($orders->isEmpty()) {
            return 'No order ends with '.$number.'.';
        }
        if ($orders->count() > 1) {
            return "More than one order ends with that:\n".$orders->map(fn (Order $o) => '• '.$o->order_number.', '.$o->created_at?->format('j M').', '.Money::format((float) $o->total_amount))->implode("\n");
        }
        $order = $orders->first()->load(['user', 'sellerOrders.seller', 'items']);
        $place = trim($order->shipping_city.', '.$order->shipping_state, ', ');
        $lines = [
            'Order '.$order->order_number.' ('.$order->created_at?->timezone('Indian/Maldives')->format('j M Y, H:i').')',
            'Status: '.str_replace('_', ' ', (string) $order->status).' · Payment: '.str_replace('_', ' ', (string) $order->payment_method).', '.str_replace('_', ' ', (string) $order->payment_status),
            'Total: '.Money::format((float) $order->total_amount).' · '.(int) $order->items->sum('quantity').' items',
            'Customer: '.($order->user ? $order->user->name : 'Guest').($order->shipping_phone ? ', '.$order->shipping_phone : '').($place !== '' ? ', '.$place : ''),
        ];
        foreach ($order->sellerOrders as $part) {
            $lines[] = '• '.($part->seller?->shopName() ?? 'Shop').': '.str_replace('_', ' ', (string) $part->status).', '.Money::format((float) $part->subtotal)
                .($part->tracking_number ? ', tracking '.$part->tracking_number : '').($part->expected_delivery_date ? ', due '.$part->expected_delivery_date->format('j M') : '');
        }
        $lines[] = route('admin.orders.show', $order);

        return implode("\n", $lines);
    }

    protected function customer(string $who): string
    {
        if (mb_strlen($who) < 3) {
            return 'Send a phone number, an email or a name: /customer 7771234';
        }
        $digits = preg_replace('/[^0-9]/', '', $who) ?? '';
        $found = User::query()->whereDoesntHave('roles', fn ($q) => $q->whereIn('name', (array) config('staff.roles', [])))
            ->where(fn ($q) => $q->where('email', $who)->orWhere('name', 'like', '%'.$who.'%')
                ->when(strlen($digits) >= 5, fn ($q) => $q->orWhereRaw("REPLACE(REPLACE(phone, ' ', ''), '-', '') like ?", ['%'.$digits])))
            ->orderByDesc('id')->limit(5)->get();
        if ($found->isEmpty()) {
            return 'Nobody found for "'.Str::limit($who, 40).'".';
        }
        if ($found->count() > 1) {
            return "More than one person:\n".$found->map(fn (User $u) => '• '.$u->name.($u->phone ? ', '.$u->phone : '').', '.$u->email)->implode("\n")."\nSend the phone number or email of one.";
        }
        $customer = $found->first();
        $orders = Order::where('user_id', $customer->id)->whereNotNull('placed_notified_at');
        $paid = (clone $orders)->where('payment_status', 'paid')->where('status', '!=', 'cancelled');
        $lines = [
            $customer->name.($customer->phone ? ', '.$customer->phone : '').', '.$customer->email,
            'Joined '.$customer->created_at?->format('j M Y').' · '.(clone $orders)->count().' orders, '.(clone $paid)->count().' paid, '.Money::format((float) (clone $paid)->sum('total_amount')).' spent',
        ];
        foreach ((clone $orders)->latest('id')->limit(3)->get() as $order) {
            $lines[] = '• '.$order->order_number.', '.$order->created_at?->format('j M').', '.Money::format((float) $order->total_amount).', '.str_replace('_', ' ', (string) $order->status);
        }
        $lines[] = route('admin.customers.show', $customer);

        return implode("\n", $lines);
    }

    protected function shop(string $name): string
    {
        if (mb_strlen($name) < 2) {
            return 'Send the shop\'s name, or part of it: /shop reef';
        }
        $shops = User::where('is_seller', true)->where('business_name', 'like', '%'.$name.'%')->orderBy('business_name')->limit(6)->get();
        if ($shops->isEmpty()) {
            return 'No shop has "'.Str::limit($name, 40).'" in its name.';
        }
        if ($shops->count() > 1) {
            return "More than one shop:\n".$shops->map(fn (User $s) => '• '.$s->shopName())->implode("\n");
        }
        $shop = $shops->first();
        $week = now()->subDays(7);
        $sold = SellerOrder::where('seller_id', $shop->id)->where('status', '!=', 'cancelled')->whereHas('order', fn ($q) => $q->where('paid_at', '>=', $week));
        $lines = [
            $shop->shopName().' ('.match (true) {
                $shop->status === 'suspended' => 'suspended', ! $shop->seller_approved => 'waiting for approval', $shop->isOnHoliday() => 'on holiday', default => 'open'
            }.')',
            'Products on sale: '.Product::where('seller_id', $shop->id)->where('is_active', true)->count().' · waiting for approval: '.Product::where('seller_id', $shop->id)->where('is_active', false)->whereNull('approved_at')->count(),
            'Last 7 days: '.(clone $sold)->count().' paid orders, '.Money::format((float) (clone $sold)->sum('subtotal')),
            'To pack or send now: '.SellerOrder::where('seller_id', $shop->id)->whereIn('status', ['pending', 'processing'])->whereHas('order', fn ($q) => $q->where('status', '!=', 'cancelled')->whereNotNull('paid_at'))->count()
                .' · late: '.(AlertLateOrders::unstarted()->where('seller_id', $shop->id)->count() + AlertLateOrders::overdue()->where('seller_id', $shop->id)->count()),
            'Telegram: '.(TelegramLink::active()->where('shop_id', $shop->id)->whereIn('scope', TelegramLink::SHOP_SCOPES)->exists() ? 'connected' : 'not connected').($shop->phone ? ' · Phone: '.$shop->phone : ''),
            route('admin.sellers.performance', $shop),
        ];

        return implode("\n", $lines);
    }

    protected function late(): string
    {
        $unstarted = AlertLateOrders::unstarted()->with('order', 'seller')->orderBy('id')->limit(40)->get();
        $overdue = AlertLateOrders::overdue()->with('order', 'seller')->orderBy('expected_delivery_date')->limit(40)->get();
        if ($unstarted->isEmpty() && $overdue->isEmpty()) {
            return 'No late orders. Well done.';
        }
        $lines = [];
        foreach ([['Paid but not started ('.$unstarted->count().'):', $unstarted], ['Sent but past their delivery date ('.$overdue->count().'):', $overdue]] as [$title, $parts]) {
            if ($parts->isEmpty()) {
                continue;
            }
            $lines[] = $title;
            foreach ($parts->groupBy('seller_id') as $ofShop) {
                $lines[] = '• '.($ofShop->first()->seller?->shopName() ?? 'Shop').': '.$ofShop->take(6)->map(fn (SellerOrder $p) => $p->order?->order_number)->implode(', ').($ofShop->count() > 6 ? ' and '.($ofShop->count() - 6).' more' : '');
            }
        }
        $lines[] = route('admin.orders');

        return implode("\n", $lines);
    }

    protected function lowStock(): string
    {
        $best = DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.created_at', '>=', now()->subDays(30))->where('orders.status', '!=', 'cancelled')->whereNull('orders.deleted_at')
            ->groupBy('order_items.product_id')->orderByRaw('SUM(order_items.quantity) DESC')->limit(30)
            ->selectRaw('order_items.product_id, SUM(order_items.quantity) as sold')->pluck('sold', 'product_id');
        $low = Product::whereIn('id', $best->keys())->where('is_active', true)->where('stock_quantity', '<=', 3)->with('seller')->get()->sortByDesc(fn (Product $p) => (int) $best[$p->id]);
        if ($low->isEmpty()) {
            return 'None of the best sellers is running out.';
        }
        $lines = ['Best sellers almost out of stock:'];
        foreach ($low->take(20) as $product) {
            $lines[] = '• '.Str::limit((string) $product->getTranslation('name', 'en', false), 50).' ('.($product->seller?->shopName() ?? 'shop').'): '.(int) $product->stock_quantity.' left, '.(int) $best[$product->id].' sold in 30 days';
        }

        return implode("\n", $lines);
    }

    /**
     * "/tell shops The site is closed for an hour tonight" or "/tell Reef Goods Please answer your messages": a
     * note from iruali to the Telegram of every shop, or of the one named. Says how many it reached.
     */
    protected function tell(string $argument, User $staff): string
    {
        if (! preg_match('/^(shops|all)\s+(.{5,})$/isu', $argument, $m)) {
            $shop = User::where('is_seller', true)->where('seller_approved', true)->get()
                ->filter(fn (User $s) => $s->business_name && stripos($argument, (string) $s->business_name) === 0)->sortByDesc(fn (User $s) => mb_strlen((string) $s->business_name))->first();
            if (! $shop || mb_strlen(trim(mb_substr($argument, mb_strlen((string) $shop->business_name)))) < 5) {
                return "Write who and what:\n/tell shops The site closes for an hour at 10 tonight\n/tell Reef Goods Please answer your customer's message";
            }
            $shops = collect([$shop]);
            $text = trim(mb_substr($argument, mb_strlen((string) $shop->business_name)));
        } else {
            $shops = User::where('is_seller', true)->where('seller_approved', true)->where('status', '!=', 'suspended')->get();
            $text = trim($m[2]);
        }
        $text = Str::limit($text, 1000);
        $reached = 0;
        foreach ($shops as $shop) {
            // The owner's own chat and the shop's group, never single staff
            $links = TelegramLink::active()->where('shop_id', $shop->id)->whereIn('scope', [TelegramLink::SHOP_OWNER, TelegramLink::SHOP_GROUP])->get()->unique('chat_id');
            $got = false;
            foreach ($links as $link) {
                $got = $this->sender->deliver($link, 'message', "From iruali:\n".$text) || $got;
            }
            $reached += $got ? 1 : 0;
        }
        Audit::record('telegram.told_shops', null, ['to' => $shops->count() === 1 ? $shops->first()->shopName() : 'every shop', 'reached' => $reached, 'text' => $text, 'source' => 'telegram'])
            ?->forceFill(['user_id' => $staff->id, 'ip' => null, 'user_agent' => 'Telegram'])->save();

        return $shops->count() === 1
            ? ($reached ? 'Sent to '.$shops->first()->shopName().'.' : $shops->first()->shopName().' has no Telegram connected, so it was not sent. Write to it from Admin → Messages.')
            : 'Sent to '.$reached.' of '.$shops->count().' shops (the others have no Telegram connected).';
    }
}
