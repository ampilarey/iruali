<?php

namespace App\Services\Telegram;

use App\Jobs\ReadListingPhotos;
use App\Models\AiListing;
use App\Models\Order;
use App\Models\Product;
use App\Models\SellerOrder;
use App\Models\TelegramLink;
use App\Models\User;
use App\Services\Ai\AiAccess;
use App\Services\Ai\ListingGate;
use App\Services\Ai\ListingPhotos;
use App\Services\FulfilmentService;
use App\Services\PreorderConfirmService;
use App\Services\StockEdits;
use App\Services\Telegram;
use App\Support\Audit;
use App\Support\Money;
use App\Support\ShopHoliday;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * What a shop can do from Telegram beyond its order buttons: /stock (then reply with a number, or "Sold out"),
 * /holiday on and off, /preorders (confirm or decline the ones waiting for the shop), "Ready for pickup", the
 * tracking details after "Mark as sent" (a reply), and a product photo sent to the bot, which starts a listing
 * helper draft. Whoever does it connected their own Telegram and may do the same in the Seller Centre (the owner,
 * or staff whose role has that page), checked every time; what changes something is in the audit log as them.
 */
class ShopTools
{
    public function __construct(protected TelegramActions $shops, protected FulfilmentService $fulfilment, protected Telegram $telegram) {}

    public static function handles(string $data): bool
    {
        return (bool) preg_match('/^(rdy|scf|sdc|s0):\d+/', $data);
    }

    // ---- Buttons ----------------------------------------------------------------------------------

    /**
     * @return array{0: string, 1: bool, 2?: list<list<array{text: string, data?: string, url?: string}>>|null}
     */
    public function press(string $data, string $from): array
    {
        $parts = explode(':', $data);
        $id = (int) ($parts[1] ?? 0);
        $yes = ($parts[2] ?? null) === 'y';

        return match ($parts[0]) {
            'rdy' => $this->readyForPickup($id, $from),
            'scf' => $this->preorder($id, true, $yes, $from),
            'sdc' => $this->preorder($id, false, $yes, $from),
            's0' => $this->soldOut($id, $yes, $from),
            default => ['This button no longer works.', true],
        };
    }

    /** @return array{0: string, 1: bool} */
    protected function readyForPickup(int $partId, string $from): array
    {
        $part = SellerOrder::with('order')->find($partId);
        if (! $part || ! $part->order || ! $part->seller_id) {
            return ['This order is no longer there.', true];
        }
        if (! $actor = $this->shops->shopActor($from, (int) $part->seller_id, 'seller.orders.pickup.ready')) {
            return [$this->connectFirst(), false];
        }
        $state = $this->fulfilment->pickupReadiness($part);
        if ($state !== 'ok' || ! $this->fulfilment->markReadyForPickup($part)) {
            return [match ($state) {
                'not_pickup' => 'The customer chose delivery for this order, not pickup.',
                'unpaid' => 'Wait until the customer has paid before getting it ready for pickup.',
                'ready' => 'This order is already marked ready for pickup.',
                'collected' => 'The customer has already collected this order.',
                'awaiting_stock' => 'These pre-order items are still waiting for their stock.',
                'balance' => 'Wait until the customer has paid the balance of this pre-order.',
                'ok' => 'It could not be marked ready right now. Open it in the Seller Centre.',
                default => 'This order was cancelled. Do not hand over these items.',
            }, in_array($state, ['ready', 'collected', 'not_pickup'], true) || $state === 'cancelled'];
        }
        $this->audit('order.pickup_ready', $part->order, $actor, ['order_number' => $part->order->order_number]);

        return ['Order '.$part->order->order_number.' is ready for pickup (by '.$actor->name.'). The customer was sent the pickup code: ask for it when they come, and enter it in the Seller Centre.', true];
    }

    /** @return array{0: string, 1: bool, 2?: list<list<array{text: string, data?: string, url?: string}>>|null} */
    protected function preorder(int $orderId, bool $confirm, bool $yes, string $from): array
    {
        $order = Order::find($orderId);
        $service = app(PreorderConfirmService::class);
        $shopId = (int) $order?->sellerOrders()->whereNotNull('seller_id')->value('seller_id');
        if (! $order || $shopId === 0) {
            return ['This order is no longer there.', true];
        }
        if (! $actor = $this->shops->shopActor($from, $shopId, $confirm ? 'seller.preorders.confirm' : 'seller.preorders.decline')) {
            return [$this->connectFirst(), false];
        }
        if (! $order->awaitingConfirmation()) {
            return ['Order '.$order->order_number.' is no longer waiting for you to confirm it.', true];
        }
        if (! $yes) {
            return [$confirm ? 'Can you get '.$order->order_number.'? The customer is sent a link to pay.' : 'Cancel '.$order->order_number.' because you cannot get it? The customer is told.', false, [[
                ['text' => $confirm ? 'Yes, I can get it' : 'Yes, cancel it', 'data' => ($confirm ? 'scf:' : 'sdc:').$order->id.':y'],
                ['text' => 'Open', 'url' => route('seller.preorders')],
            ]]];
        }
        if (! ($confirm ? $service->confirm($order, $actor) : $service->decline($order, $actor))) {
            return ['Order '.$order->order_number.' is no longer waiting for you to confirm it.', true];
        }

        return [$confirm
            ? 'Confirmed (by '.$actor->name.'). The customer was sent a link to pay '.Money::format($order->cardAmount()).'. We will tell you when it is paid: order the item then.'
            : 'Order '.$order->order_number.' is cancelled (by '.$actor->name.'). The customer was told you cannot get the item.', true];
    }

    /** @return array{0: string, 1: bool, 2?: list<list<array{text: string, data?: string, url?: string}>>|null} */
    protected function soldOut(int $productId, bool $yes, string $from): array
    {
        $product = Product::find($productId);
        if (! $product || ! $product->seller_id) {
            return ['This product is no longer there.', true];
        }
        if (! $actor = $this->shops->shopActor($from, (int) $product->seller_id, 'seller.stock.update')) {
            return [$this->connectFirst(), false];
        }
        if (StockEdits::linked((int) $product->id)) {
            return [$this->followsBusinessStock($product), true];
        }
        if (! $yes) {
            return ['Mark '.$this->name($product).' as sold out (stock 0)?', false, [[['text' => 'Yes, sold out', 'data' => 's0:'.$product->id.':y']]]];
        }

        return [$this->setStock($product, 0, $actor), true];
    }

    // ---- Commands ---------------------------------------------------------------------------------

    /**
     * A shop command in a connected chat. Each answer is [text, buttons, card]; null: not a command of these.
     *
     * @param  Collection<int, TelegramLink>  $links  the chat's active shop connections
     * @return list<array{text: string, buttons: list<list<array{text: string, data?: string, url?: string}>>, card: ?string}>|null
     */
    public function command(string $command, string $argument, Collection $links, string $from): ?array
    {
        $link = $links->first(fn (TelegramLink $l) => in_array($l->scope, TelegramLink::SHOP_SCOPES, true));
        if (! $link || ! $link->shop) {
            return null;
        }
        $say = fn (string $text) => [['text' => $text, 'buttons' => [], 'card' => null]];

        return match ($command) {
            'stock' => $this->shops->shopActor($from, (int) $link->shop_id, 'seller.stock.update') ? $this->stockList($link->shop, trim($argument)) : $say($this->connectFirst()),
            'items' => \App\Business\Billing\BusinessAccess::readable($link->shop, 'stock') && $this->shops->shopActor($from, (int) $link->shop_id, 'seller.business.items.index')
                ? $say($this->itemsList($link->shop, trim($argument))) : null,
            'owe' => \App\Business\Billing\BusinessAccess::readable($link->shop, 'buying') && $this->shops->shopActor($from, (int) $link->shop_id, 'seller.business.owe')
                ? $say($this->oweList($link->shop)) : null,
            'owed' => \App\Business\Billing\BusinessAccess::readable($link->shop, 'selling') && $this->shops->shopActor($from, (int) $link->shop_id, 'seller.business.owed')
                ? $say($this->owedList($link->shop)) : null,
            'business' => \App\Business\Billing\BusinessAccess::readable($link->shop, 'money') && $this->shops->shopActor($from, (int) $link->shop_id, 'seller.business.dashboard')
                ? $say($this->businessToday($link->shop)) : null,
            'trips' => \App\Business\Billing\BusinessAccess::readable($link->shop, 'trips') && $this->shops->shopActor($from, (int) $link->shop_id, 'seller.business.trips.index')
                ? $say($this->tripsSoFar($link->shop)) : null,
            'holiday' => $say($this->holiday($link->shop, strtolower(trim($argument)), $from)),
            'preorders' => $this->shops->shopActor($from, (int) $link->shop_id, 'seller.preorders.confirm') ? $this->preordersWaiting($link->shop) : $say($this->connectFirst()),
            default => null,
        };
    }

    /**
     * The products lowest on stock (or those matching a word), one message each: reply to it with the new number.
     *
     * @return list<array{text: string, buttons: list<list<array{text: string, data?: string, url?: string}>>, card: ?string}>
     */
    protected function stockList(User $shop, string $search): array
    {
        $products = Product::where('seller_id', $shop->id)->where('is_active', true)->where(fn ($q) => $q->where('has_variants', false)->orWhere('shared_stock', true))
            ->when($search !== '', fn ($q) => $q->where('search_text', 'like', '%'.$search.'%'))
            ->orderBy('stock_quantity')->orderBy('id')->limit(8)->get();
        if ($products->isEmpty()) {
            return [['text' => $search !== '' ? 'No product of yours matches "'.Str::limit($search, 40).'".' : 'You have no products on sale yet.', 'buttons' => [], 'card' => null]];
        }
        $cards = [['text' => ($search !== '' ? 'Matching "'.Str::limit($search, 40).'"' : 'Your products lowest on stock').'. Reply to a product\'s message with its new stock number. For others: /stock mug', 'buttons' => [[['text' => 'All stock (website)', 'url' => route('seller.stock')]]], 'card' => null]];
        foreach ($products as $product) {
            // A listing linked to a Business tools item follows the item's stock: shown, not changed here
            $linked = StockEdits::linked((int) $product->id);
            $cards[] = [
                'text' => $this->name($product).': '.(int) $product->stock_quantity.' in stock.'.($linked ? ' It follows your Business tools stock: change it there.' : ''),
                'buttons' => ! $linked && (int) $product->stock_quantity > 0 ? [[['text' => 'Sold out', 'data' => 's0:'.$product->id]]] : [],
                'card' => 'stock:'.$product->id,
            ];
        }

        return $cards;
    }

    /**
     * Business tools stock (part 3): the items lowest against their reorder level, or those matching a word.
     * Read only; changes are made on the website, where a reason is asked for.
     */
    protected function itemsList(User $shop, string $search): string
    {
        return \App\Business\Support\BusinessContext::for($shop, function () use ($search): string {
            // Low ones first (Item::isLow()), then the least in stock: ten, picked by the database
            $items = \App\Business\Models\Item::active()->where('tracks_stock', true)
                ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', '%'.$search.'%')->orWhere('name_dv', 'like', '%'.$search.'%')->orWhere('code', $search)))
                ->orderByRaw('CASE WHEN reorder_level IS NOT NULL AND stock_qty <= reorder_level THEN 0 ELSE 1 END')
                ->orderBy('stock_qty')->orderBy('name')->limit(10)->get();
            if ($items->isEmpty()) {
                return $search !== '' ? 'No item matches "'.Str::limit($search, 40).'".' : 'No stock items yet. Add them in Business tools → Stock.';
            }
            $lines = [$search !== '' ? 'Items matching "'.Str::limit($search, 40).'":' : 'Your items, lowest first:'];
            foreach ($items as $item) {
                $lines[] = ($item->isLow() ? '⚠️ ' : '• ').$item->name.': '.\App\Business\Support\Num::plain(\App\Business\Support\Num::toInt((string) $item->stock_qty, 3), 3).' '.$item->unit;
            }
            $lines[] = 'Business stock: '.route('seller.business.items.index');

            return implode("\n", $lines);
        });
    }

    /** Business tools → What I owe (part 4): totals by supplier, the overdue first. */
    protected function oweList(User $shop): string
    {
        return \App\Business\Support\BusinessContext::for($shop, function (): string {
            $rows = app(\App\Business\Services\Balances::class)->owedToSuppliers();
            if ($rows->isEmpty()) {
                return 'You owe no supplier anything.';
            }
            $lines = ['You owe '.\App\Support\Money::format($rows->sum('owed') / 100).':'];
            foreach ($rows->take(15) as $row) {
                $lines[] = ($row['late'] > 0 ? '⚠️ ' : '• ').$row['party']->name.': '.\App\Support\Money::format($row['owed'] / 100).($row['late'] > 0 ? ' ('.$row['late'].' days late)' : '');
            }
            $lines[] = 'Pay on the website: '.route('seller.business.owe');

            return implode("\n", $lines);
        });
    }

    /** Business tools → Who owes me (part 5): totals by customer, the overdue first. */
    protected function owedList(User $shop): string
    {
        return \App\Business\Support\BusinessContext::for($shop, function (): string {
            $rows = app(\App\Business\Services\Balances::class)->owedByCustomers();
            if ($rows->isEmpty()) {
                return 'No customer owes you anything.';
            }
            $lines = ['Customers owe you '.\App\Support\Money::format($rows->sum('owed') / 100).':'];
            foreach ($rows->take(15) as $row) {
                $lines[] = ($row['late'] > 0 ? '⚠️ ' : '• ').$row['party']->name.': '.\App\Support\Money::format($row['owed'] / 100).($row['late'] > 0 ? ' ('.$row['late'].' days late)' : '');
            }
            $lines[] = 'Remind or record a payment: '.route('seller.business.owed');

            return implode("\n", $lines);
        });
    }

    /** Business tools → today (part 6): sales, money in and out, and what is due this week. */
    protected function businessToday(User $shop): string
    {
        return \App\Business\Support\BusinessContext::for($shop, function (): string {
            if (\App\Business\Models\Setting::current() === null) {
                return 'Set up Business tools first: '.route('seller.business.setup');
            }
            $books = app(\App\Business\Services\Books::class);
            $money = fn (int $laari) => \App\Support\Money::format($laari / 100);
            // Real money in and out: each entry's net change over the cash and bank accounts, so money moved between
            // the shop's own accounts nets to nothing, and an entry undone (with the entry undoing it) is left out
            $in = $out = 0;
            $entries = \App\Business\Models\EntryLine::query()->join('biz_entries', 'biz_entries.id', '=', 'biz_entry_lines.entry_id')
                ->join('biz_accounts', 'biz_accounts.id', '=', 'biz_entry_lines.account_id')->where('biz_accounts.is_money', true)
                ->whereDate('biz_entries.date', today()->toDateString())->whereNull('biz_entries.reverses_id')->whereNull('biz_entries.reversed_by_id')
                ->groupBy('biz_entry_lines.entry_id')->toBase()->selectRaw('SUM(biz_entry_lines.debit) AS d, SUM(biz_entry_lines.credit) AS c')->get();
            foreach ($entries as $entry) {
                $net = \App\Business\Support\Num::toInt((string) $entry->d, 2) - \App\Business\Support\Num::toInt((string) $entry->c, 2);
                if ($net > 0) {
                    $in += $net;
                } else {
                    $out -= $net;
                }
            }
            $due = fn (string $kind) => \App\Business\Models\Doc::query()->where('kind', $kind)->where('status', 'posted')->whereColumn('paid', '<', 'total')
                ->whereNotNull('due_date')->whereDate('due_date', '<=', today()->addDays(7)->toDateString())->get()->sum(fn ($doc) => $doc->openLaari());

            return implode("\n", [
                'Business today ('.today()->format('j M').'):',
                'Sales: '.$money(-$books->balance('sales', today(), today())),
                'Money in: '.$money($in).' · out: '.$money($out),
                'Customers to pay you this week: '.$money($due('sale')),
                'Bills to pay this week: '.$money($due('purchase')),
                'Dashboard: '.route('seller.business.dashboard'),
            ]);
        });
    }

    /** Business tools → trips (part 8): each open trip (harvest) with its figures so far. */
    protected function tripsSoFar(User $shop): string
    {
        return \App\Business\Support\BusinessContext::for($shop, function (): string {
            $word = (string) (\App\Business\Models\Setting::current()?->word('trips') ?? 'Trips');
            $open = \App\Business\Models\Trip::query()->with('asset')->where('status', 'open')->latest('started_on')->limit(10)->get();
            if ($open->isEmpty()) {
                return 'No open '.mb_strtolower($word).'.';
            }
            $service = app(\App\Business\Services\TripService::class);
            $lines = ['Open '.mb_strtolower($word).':'];
            foreach ($open as $trip) {
                $f = $service->figures($trip);
                $lines[] = '• '.$trip->name.' ('.$trip->asset?->name.'): in '.\App\Support\Money::format($f['income'] / 100).', out '.\App\Support\Money::format($f['expenses'] / 100).', profit '.\App\Support\Money::format($f['profit'] / 100);
            }
            $lines[] = 'Settle on the website: '.route('seller.business.trips.index');

            return implode("\n", $lines);
        });
    }

    /** A reply to a product's /stock message: the new number. */
    public function stockReply(int $productId, TelegramLink $link, string $from, string $text): string
    {
        $product = Product::find($productId);
        if (! $product || (int) $product->seller_id !== (int) $link->shop_id) {
            return 'This product is no longer there.';
        }
        if (! $actor = $this->shops->shopActor($from, (int) $link->shop_id, 'seller.stock.update')) {
            return $this->connectFirst();
        }
        if (StockEdits::linked((int) $product->id)) {
            return $this->followsBusinessStock($product);
        }
        if (! preg_match('/^\d{1,5}$/', trim($text))) {
            return 'Reply with the number in stock now, like 12.';
        }

        return $this->setStock($product, (int) trim($text), $actor);
    }

    protected function setStock(Product $product, int $stock, User $actor): string
    {
        $before = (int) $product->fresh()->stock_quantity;
        // The same rules as the stock page: stock arriving for waiting pre-orders is handed to them first
        app(StockEdits::class)->apply([$product->id => $stock], [], ['products' => [$product->id => $before]], 'telegram');
        $after = (int) $product->fresh()->stock_quantity;
        $this->audit('product.stock', $product, $actor, ['from' => $before, 'to' => $after]);

        return $this->name($product).': stock is now '.$after.' (was '.$before.', by '.$actor->name.').'
            .($after !== $stock ? ' Some of what arrived went to pre-orders that were waiting.' : '');
    }

    protected function holiday(User $shop, string $argument, string $from): string
    {
        if (! in_array($argument, ['on', 'off'], true)) {
            return ($shop->isOnHoliday() ? 'Holiday mode is ON'.($shop->holiday_until ? ' until '.ShopHoliday::date($shop) : '').': customers see your products but cannot order.' : 'Holiday mode is off: customers can order.')
                ."\n/holiday on - nobody can order until you switch it off\n/holiday off - open again\nFor a back-on date or a message to customers, use the Seller Centre.";
        }
        if (! $actor = $this->shops->shopActor($from, (int) $shop->id, 'seller.settings.holiday.update')) {
            return 'Only the shop\'s owner (or staff with its settings), from their own connected Telegram, can change holiday mode.';
        }
        $on = $argument === 'on';
        if ($on === $shop->isOnHoliday()) {
            return 'Holiday mode is already '.$argument.'.';
        }
        $shop->forceFill(['holiday_mode' => $on, 'holiday_until' => null, 'holiday_started_at' => $on ? now() : null])->save();
        $this->audit('seller.holiday', $shop, $actor, ['on' => $on]);

        return $on
            ? 'Holiday mode is on (by '.$actor->name.'). Customers can see your products but cannot order until you send /holiday off. Orders already placed carry on.'
            : 'Holiday mode is off (by '.$actor->name.'). Customers can order from your shop again.';
    }

    /**
     * @return list<array{text: string, buttons: list<list<array{text: string, data?: string, url?: string}>>, card: ?string}>
     */
    protected function preordersWaiting(User $shop): array
    {
        $orders = Order::where('confirm_first', true)->whereNull('availability_confirmed_at')->whereNull('availability_declined_at')->where('status', '!=', 'cancelled')
            ->whereHas('sellerOrders', fn ($q) => $q->where('seller_id', $shop->id))->with('items')->orderBy('id')->limit(8)->get();
        if ($orders->isEmpty()) {
            return [['text' => 'No pre-orders are waiting for you to confirm.', 'buttons' => [], 'card' => null]];
        }

        return $orders->map(fn (Order $order) => [
            'text' => 'Pre-order '.$order->order_number.' waits for your yes: '.$order->items->take(4)->map(fn ($i) => $i->displayName().' × '.$i->quantity)->implode(', ').'. Can you get it?',
            'buttons' => self::preorderButtons($order),
            'card' => null,
        ])->values()->all();
    }

    /** @return list<list<array{text: string, data?: string, url?: string}>> */
    public static function preorderButtons(Order $order): array
    {
        return [[['text' => 'I can get it…', 'data' => 'scf:'.$order->id], ['text' => 'I cannot…', 'data' => 'sdc:'.$order->id]]];
    }

    // ---- Tracking, as a reply after "Mark as sent" -----------------------------------------------

    public function trackingReply(int $partId, TelegramLink $link, string $from, string $text): string
    {
        $part = SellerOrder::with('order')->find($partId);
        if (! $part || ! $part->order || (int) $part->seller_id !== (int) $link->shop_id) {
            return 'This order is no longer there.';
        }
        if (! $actor = $this->shops->shopActor($from, (int) $link->shop_id, 'seller.orders.tracking')) {
            return $this->connectFirst();
        }
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? '');
        if ($text === '' || mb_strlen($text) > 150) {
            return 'Reply with the tracking number, or the boat or flight it is on (150 characters at most).';
        }
        // One word of letters and digits reads as a tracking number; anything else as the boat or flight
        $field = preg_match('/^[A-Za-z0-9-]{6,40}$/', $text) && preg_match('/\d/', $text) ? 'tracking_number' : 'vessel_or_flight';
        $this->fulfilment->updateTracking($part, [$field => $text]);
        $this->audit('order.tracking', $part->order, $actor, [$field => $text, 'order_number' => $part->order->order_number]);

        return 'Saved for '.$part->order->order_number.' ('.($field === 'tracking_number' ? 'tracking number' : 'boat or flight').': '.$text.'). The customer sees it on their order.';
    }

    // ---- A product photo sent to the bot: a listing helper draft -----------------------------------

    /**
     * A photo in someone's own chat. Null: not for the listing helper (no shop of theirs may use it), so the
     * bot's usual answer applies.
     *
     * @param  array<string, mixed>  $message
     */
    public function photo(array $message, string $chatId): ?string
    {
        $links = TelegramLink::active()->where('chat_id', $chatId)->whereIn('scope', [TelegramLink::SHOP_OWNER, TelegramLink::SHOP_STAFF])->with(['user', 'shop'])->get();
        $link = $links->first(fn (TelegramLink $l) => $l->shop && AiAccess::allowed($l->shop) && $this->shops->shopActor($chatId, (int) $l->shop_id, 'seller.products.from-photos.store'));
        if (! $link || ! $link->shop || ! $link->user) {
            return null;
        }
        $shop = $link->shop;
        $gate = app(ListingGate::class);
        if ($gate->mustAgree($shop)) {
            return 'Before the first one, the shop\'s owner has to agree to what the listing helper costs: '.route('seller.products.from-photos');
        }
        $sizes = array_values(array_filter((array) ($message['photo'] ?? []), 'is_array'));
        $fileId = (string) (end($sizes)['file_id'] ?? '');
        if ($fileId === '') {
            return null;
        }
        $photos = app(ListingPhotos::class);

        // Several photos sent together (an album) are one product: the later ones join the first one's draft
        $album = isset($message['media_group_id']) ? 'telegram.album.'.$chatId.'.'.$message['media_group_id'] : null;
        $listing = $album ? AiListing::find((int) Cache::get($album)) : null;
        if ($listing && $listing->status === AiListing::READING && count((array) $listing->photos) < app(\App\Services\Ai\AiSettings::class)->photosFor($shop)) {
            $paths = $this->store($photos, $listing, $fileId, count((array) $listing->photos));
            $listing->update(['photos' => array_merge((array) $listing->photos, $paths)]);

            return ''; // said once, for the first photo
        }
        if ($problem = $gate->problem($shop)) {
            return $problem;
        }

        $note = trim((string) ($message['caption'] ?? ''));
        $listing = AiListing::create(['seller_id' => $shop->id, 'user_id' => $link->user->id, 'status' => AiListing::READING, 'note' => $note !== '' ? mb_substr($note, 0, 200) : null]);
        $paths = $this->store($photos, $listing, $fileId, 0);
        if ($paths === []) {
            $photos->deleteAll($listing);
            $listing->delete();

            return 'That photo could not be opened. Send it again as a photo (not as a file), or use the Seller Centre.';
        }
        $listing->update(['photos' => $paths]);
        if ($album) {
            Cache::put($album, $listing->id, now()->addMinutes(2));
        }
        // A little later, so the rest of an album can join
        ReadListingPhotos::dispatch($listing)->delay(now()->addSeconds($album ? 20 : 0));

        return 'Reading your photo'.($album ? 's' : '').' for a new product in '.$shop->shopName().'. You will get a message here when the draft is ready (about a minute). Send more photos of the same product together, as an album, with a note as the caption if you like.';
    }

    /** @return list<string> */
    protected function store(ListingPhotos $photos, AiListing $listing, string $fileId, int $offset): array
    {
        $bytes = $this->telegram->download($fileId);
        if ($bytes === null) {
            return [];
        }
        $tmp = tempnam(sys_get_temp_dir(), 'tg');
        file_put_contents((string) $tmp, $bytes);
        try {
            // (keys continue after the photos already there, so file names never clash)
            return $photos->store($listing, [$offset => new UploadedFile((string) $tmp, 'photo.jpg', 'image/jpeg', null, true)]);
        } finally {
            @unlink((string) $tmp);
        }
    }

    /** Said for a listing linked to a Business tools item (part 10): only Business tools sets its stock. */
    protected function followsBusinessStock(Product $product): string
    {
        return $this->name($product).' follows your Business tools stock (it is linked to an item), so its stock is not changed here. Change the item\'s stock in Business tools: '.route('seller.business.items.index');
    }

    protected function connectFirst(): string
    {
        return 'Connect your own Telegram in the Seller Centre (Settings → Telegram) to do this from here. It follows what you may do in the Seller Centre.';
    }

    protected function name(Product $product): string
    {
        return Str::limit((string) ($product->getTranslation('name', 'en', false) ?: 'The product'), 60);
    }

    /** @param  array<string, mixed>  $details */
    protected function audit(string $action, \Illuminate\Database\Eloquent\Model $subject, User $actor, array $details): void
    {
        Audit::record($action, $subject, $details + ['source' => 'telegram'])?->forceFill(['user_id' => $actor->id, 'ip' => null, 'user_agent' => 'Telegram'])->save();
    }
}
