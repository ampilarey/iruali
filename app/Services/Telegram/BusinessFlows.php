<?php

namespace App\Services\Telegram;

use App\Business\Billing\BusinessAccess;
use App\Business\Models\Account;
use App\Business\Models\Asset;
use App\Business\Models\DocLine;
use App\Business\Models\EntryLine;
use App\Business\Models\Item;
use App\Business\Models\Party;
use App\Business\Models\Setting;
use App\Business\Models\StockMove;
use App\Business\Models\Trip;
use App\Business\Services\Books;
use App\Business\Services\BooksException;
use App\Business\Services\DocService;
use App\Business\Services\MoneyService;
use App\Business\Services\PaymentService;
use App\Business\Services\StockService;
use App\Business\Services\TripService;
use App\Business\Support\BusinessContext;
use App\Business\Support\Num;
use App\Models\TelegramFlow;
use App\Models\TelegramLink;
use App\Models\User;
use App\Services\Telegram;
use App\Support\Money;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Business tools on Telegram, guided (docs/BUSINESS_TOOLS_BUILD.md, part 7): Bought, Sold, Paid a
 * supplier, Got paid, Expense and Count; Paid a worker (part 11); the trip and processing entries. One flow per
 * chat asks one thing at a time, with buttons where it can, shows the whole entry and posts only on "Confirm"
 * (claimed once, in one transaction), through the same service call the website makes. "Cancel" at every step.
 * An answer that does not fit is asked again once, with an example; a second one stops the flow (never at the
 * whole entry, which is shown again). The person is checked with TelegramActions::shopActor() against the
 * website's own route, at the start and again at "Confirm". Forgotten after 30 minutes, pruned nightly.
 */
class BusinessFlows
{
    public const MINUTES = 30;

    /** The most a typed quantity (whole units), price and amount (MVR) can be: the website's own limits */
    public const MAX_QUANTITY = 99999999;

    public const MAX_PRICE = 99999999;

    public const MAX_AMOUNT = 999999999;

    /** The most an entry can come to before GST, in laari (MVR 999,999,999.99) */
    public const MAX_TOTAL = 99999999999;

    /** Bought and Sold take several lines (a boat's mixed catch, a wholesale order), this many at most */
    public const MAX_LINES = 10;

    /** flow => [Business tools feature, the website route it stands for, its steps] */
    public const FLOWS = [
        'bought' => ['buying', 'seller.business.purchases.store', ['party', 'item', 'quantity', 'price', 'paid', 'confirm']],
        'sold' => ['selling', 'seller.business.invoices.store', ['party', 'item', 'quantity', 'price', 'paid', 'confirm']],
        'paid' => ['buying', 'seller.business.supplier-payments.store', ['party', 'amount', 'account', 'confirm']],
        'gotpaid' => ['selling', 'seller.business.customer-payments.store', ['party', 'amount', 'account', 'confirm']],
        'expense' => ['money', 'seller.business.expenses.store', ['category', 'amount', 'account', 'photo', 'confirm']],
        'count' => ['stock', 'seller.business.items.adjust', ['item', 'counted', 'confirm']],
        'paidworker' => ['staff', 'seller.business.workers.pay', ['party', 'amount', 'account', 'confirm']],
        'newtrip' => ['trips', 'seller.business.trips.store', ['asset', 'crew', 'confirm']],
        'tripexpense' => ['trips', 'seller.business.trips.expenses', ['trip', 'category', 'amount', 'account', 'confirm']],
        'catch' => ['trips', 'seller.business.trips.outputs', ['trip', 'item', 'quantity', 'price', 'confirm']],
        'settle' => ['trips', 'seller.business.trips.settle', ['trip', 'confirm']],
        'processed' => ['processing', 'seller.business.batches.store', ['item', 'quantity', 'outitem', 'outqty', 'confirm']],
    ];

    /** Flows whose item must keep stock */
    public const STOCK_ITEMS = ['count', 'catch', 'processed'];

    public const NAMES = ['bought' => 'Bought', 'sold' => 'Sold', 'paid' => 'Paid a supplier', 'gotpaid' => 'Got paid', 'expense' => 'Expense', 'count' => 'Count', 'paidworker' => 'Paid a worker',
        'newtrip' => 'New trip', 'tripexpense' => 'Trip expense', 'catch' => 'Catch', 'settle' => 'Settle', 'processed' => 'Processed'];

    public function __construct(protected TelegramActions $actions, protected Telegram $telegram) {}

    /** The flow in progress in this chat, or null (one past its 30 minutes is forgotten). */
    public function active(string $chatId): ?TelegramFlow
    {
        $flow = TelegramFlow::query()->where('chat_id', $chatId)->first();
        if ($flow !== null && $flow->expires_at->isPast()) {
            $flow->delete();

            return null;
        }

        return $flow;
    }

    /**
     * Start a flow in a person's own chat. Null when the chat has no shop with that feature at all (the
     * command is then not for this chat).
     *
     * @param  Collection<int, TelegramLink>  $links
     * @return list<array{text: string, buttons: list<list<array{text: string, data?: string, url?: string}>>}>|null
     */
    public function start(string $flow, string $chatId, string $from, Collection $links): ?array
    {
        [$feature, $route] = self::FLOWS[$flow];
        $shopLinks = $links->filter(fn (TelegramLink $l) => in_array($l->scope, TelegramLink::SHOP_SCOPES, true) && $l->shop && BusinessAccess::readable($l->shop, $feature))->values();
        // A chat linked to several shops: the shop where this person can do it (feature on, role allowing it)
        $link = $shopLinks->first(fn (TelegramLink $l) => BusinessAccess::on($l->shop, $feature) && $this->actions->shopActor($from, (int) $l->shop_id, $route) !== null) ?? $shopLinks->first();
        if (! $link instanceof TelegramLink || ! $link->shop) {
            return null;
        }
        $several = $links->filter(fn (TelegramLink $l) => in_array($l->scope, TelegramLink::SHOP_SCOPES, true))->pluck('shop_id')->unique()->count() > 1;
        $shopName = $several ? $link->shop->shopName() : 'your shop';
        if (! BusinessAccess::on($link->shop, $feature)) {
            return [$this->say(ucfirst((string) config('business.features.'.$feature.'.name')).' is read-only for '.$shopName.' now: nothing can be added. The shop\'s owner can see why in Seller Centre → Business tools.')];
        }
        if ($this->actions->shopActor($from, (int) $link->shop_id, $route) === null) {
            return [$this->say('Your role in '.($several ? $shopName : 'the shop').' cannot do this. Ask the shop\'s owner.')];
        }
        if (BusinessContext::for($link->shop, fn () => Setting::current()) === null) {
            return [$this->say('Set up Business tools first: '.route('seller.business.setup'))];
        }
        TelegramFlow::query()->where('chat_id', $chatId)->delete();
        $row = TelegramFlow::query()->create([
            'chat_id' => $chatId, 'from_id' => $from, 'shop_id' => $link->shop_id, 'flow' => $flow,
            'step' => self::FLOWS[$flow][2][0], 'data' => [], 'expires_at' => now()->addMinutes(self::MINUTES),
        ]);
        $name = BusinessContext::for($link->shop, fn () => $this->name($flow));

        return [$this->say($name.($several ? ' for '.$shopName : '').': press Cancel at any time.'), $this->question($row)];
    }

    /**
     * Something typed while a flow is in progress.
     *
     * @return list<array{text: string, buttons: list<list<array{text: string, data?: string, url?: string}>>}>
     */
    public function text(TelegramFlow $flow, string $text, string $from): array
    {
        if ($flow->from_id !== $from) {
            return [$this->say('Someone else is in the middle of an entry here. They can finish or press Cancel.')];
        }
        if (in_array(mb_strtolower(trim($text)), ['cancel', '/cancel'], true)) {
            return $this->cancel($flow);
        }

        return $this->answer($flow, ['text' => trim($text)]);
    }

    /**
     * A photo sent while a flow is in progress: an expense's receipt at its step. Any other photo is still the
     * entry's to answer (not used, and the person told why), so it never starts a listing helper draft.
     *
     * @param  array<string, mixed>  $message
     * @return list<array{text: string, buttons: list<list<array{text: string, data?: string, url?: string}>>}>
     */
    public function photo(TelegramFlow $flow, array $message, string $from): array
    {
        if ($flow->from_id !== $from) {
            return [$this->say('Someone else is in the middle of an entry here. They can finish or press Cancel.')];
        }
        if ($flow->step !== 'photo') {
            return [$this->say($flow->flow === 'expense'
                ? 'Keep the receipt photo for a moment: it is asked for after the account.'
                : 'A photo is not part of this entry, so it was not used. Finish the entry or press Cancel first, then send it again.'), $this->question($flow)];
        }
        $sizes = array_values(array_filter((array) ($message['photo'] ?? []), 'is_array'));
        $fileId = (string) (end($sizes)['file_id'] ?? '');

        return $this->answer($flow, ['photo' => $fileId]);
    }

    /**
     * A flow's button ("bf:..."), pressed in the chat.
     *
     * @return list<array{text: string, buttons: list<list<array{text: string, data?: string, url?: string}>>}>
     */
    public function press(string $chatId, string $from, string $data): array
    {
        $flow = $this->active($chatId);
        if ($flow === null) {
            return [$this->say('That entry has ended (after '.self::MINUTES.' minutes, or it was finished). Start again from the buttons below.')];
        }
        if ($flow->from_id !== $from) {
            return [$this->say('Someone else is in the middle of an entry here.')];
        }
        $value = substr($data, 3);
        if ($value === 'c') {
            return $this->cancel($flow);
        }
        if ($value === 'ok' && $flow->step === 'confirm') {
            return $this->confirm($flow);
        }
        if ($value === 'more' && $flow->step === 'confirm' && $this->mayAddLine($flow)) {
            return $this->addLine($flow);
        }

        return $this->answer($flow, ['press' => $value]);
    }

    /** Whether "Add a line" is offered: Bought and Sold, up to MAX_LINES lines. */
    protected function mayAddLine(TelegramFlow $flow): bool
    {
        return in_array($flow->flow, ['bought', 'sold'], true) && count((array) (((array) $flow->data)['lines'] ?? [])) + 1 < self::MAX_LINES;
    }

    /**
     * "Add a line": the line entered so far is kept, and the next one is asked for from its item.
     *
     * @return list<array{text: string, buttons: list<list<array{text: string, data?: string, url?: string}>>}>
     */
    protected function addLine(TelegramFlow $flow): array
    {
        $data = (array) $flow->data;
        $data['lines'] = array_merge((array) ($data['lines'] ?? []), [['item' => $data['item'] ?? null, 'description' => $data['description'] ?? null, 'quantity' => (int) ($data['quantity'] ?? 0), 'price' => (int) ($data['price'] ?? 0)]]);
        unset($data['item'], $data['description'], $data['quantity'], $data['price']);
        $flow->forceFill(['data' => $data, 'step' => 'item', 'misses' => 0, 'expires_at' => now()->addMinutes(self::MINUTES)])->save();

        return [$this->question($flow)];
    }

    // ---- Steps --------------------------------------------------------------------------------------

    /**
     * @param  array{text?: string, press?: string, photo?: string}  $input
     * @return list<array{text: string, buttons: list<list<array{text: string, data?: string, url?: string}>>}>
     */
    protected function answer(TelegramFlow $flow, array $input): array
    {
        // The whole entry is there: anything but "Confirm" or "Cancel" shows it again (never a miss that ends it)
        if ($flow->step === 'confirm') {
            $flow->forceFill(['expires_at' => now()->addMinutes(self::MINUTES)])->save();
            $card = $this->question($flow);
            $card['text'] = 'Press ✅ Confirm to save it, or ✖ Cancel. Typing does not save it.'."\n\n".$card['text'];

            return [$card];
        }
        $result = BusinessContext::for((int) $flow->shop_id, fn () => $this->accept($flow, $input));
        if (is_array($result)) {
            return $result; // a choice to make first (several matches)
        }
        if ($result !== null) {
            if ($flow->misses >= 1) {
                $flow->delete();

                return [$this->say($result."\nThat still does not fit, so the entry is stopped. Nothing was saved.")];
            }
            $flow->forceFill(['misses' => $flow->misses + 1, 'expires_at' => now()->addMinutes(self::MINUTES)])->save();

            return [$this->say($result), $this->question($flow)];
        }
        $steps = self::FLOWS[$flow->flow][2];
        $next = $steps[array_search($flow->step, $steps, true) + 1] ?? 'confirm';
        // A further line: paid now or owed was answered with the first one
        if ($next === 'paid' && array_key_exists('account', (array) $flow->data)) {
            $next = 'confirm';
        }
        $flow->forceFill(['step' => $next, 'misses' => 0, 'expires_at' => now()->addMinutes(self::MINUTES)])->save();

        return [$this->question($flow)];
    }

    /**
     * Take the answer for the current step into the flow's data.
     *
     * @param  array{text?: string, press?: string, photo?: string}  $input
     * @return string|list<array{text: string, buttons: list<list<array{text: string, data?: string, url?: string}>>}>|null why it does not fit, a choice to make, or null when taken
     */
    protected function accept(TelegramFlow $flow, array $input): string|array|null
    {
        $data = (array) $flow->data;
        $text = $input['text'] ?? null;
        $press = $input['press'] ?? null;

        switch ($flow->step) {
            case 'party':
                if ($press === 'cash' && $flow->flow === 'sold') {
                    $data['party'] = null;
                    break;
                }
                if ($press !== null && str_starts_with($press, 'p') && ($party = Party::query()->pickable()->find((int) substr($press, 1))) !== null) {
                    // Wages are paid to workers only, as on the website
                    if ($flow->flow === 'paidworker' && ! $party->is_worker) {
                        return $party->name.' is not one of your workers. Pick a worker from the buttons, or mark them as a worker on the website first.';
                    }
                    $data['party'] = $party->getKey();
                    break;
                }
                if ($text === null || $text === '') {
                    return 'Pick one of the buttons, or type a name. Example: '.($flow->flow === 'paidworker' ? 'Hassan' : 'Ali Boat');
                }
                $matches = $this->partiesNamed($flow->flow, $text);
                if ($matches->count() > 1) {
                    return [['text' => 'Which one?', 'buttons' => array_merge(array_map(fn ($p) => [['text' => Str::limit($p->name, 40), 'data' => 'bf:p'.$p->id]], $matches->all()), [$this->cancelRow()])]];
                }
                if ($matches->count() === 1) {
                    $data['party'] = $matches->first()->getKey();
                    break;
                }
                if ($flow->flow === 'paidworker') {
                    return 'No worker by that name. Example: Hassan';
                }
                if (in_array($flow->flow, ['paid', 'gotpaid'], true)) {
                    return 'No one by that name. Example: Ali Boat';
                }
                $data['new_party'] = mb_substr($text, 0, 150);
                $data['party'] = null;
                break;

            case 'item':
            case 'category':
                if ($flow->step === 'category') {
                    $account = $press !== null && str_starts_with($press, 'k') ? $this->categories()->firstWhere('id', (int) substr($press, 1)) : null;
                    if ($account === null && $text !== null && $text !== '') {
                        $account = $this->categories()->first(fn (Account $a) => str_contains(mb_strtolower($a->name), mb_strtolower($text)));
                    }
                    if ($account === null) {
                        return 'Pick what it was spent on from the buttons. Example: Fuel';
                    }
                    $data['category'] = $account->getKey();
                    break;
                }
                unset($data['description']);
                if ($press !== null && str_starts_with($press, 'i') && ($item = Item::query()->find((int) substr($press, 1))) !== null) {
                    $data['item'] = $item->getKey();
                    break;
                }
                if ($text === null || $text === '') {
                    return 'Pick an item, or type its name. Example: Block ice';
                }
                $matches = Item::query()->active()->where(fn ($q) => $q->where('name', 'like', '%'.$text.'%')->orWhere('name_dv', 'like', '%'.$text.'%')->orWhere('code', $text))
                    ->when(in_array($flow->flow, self::STOCK_ITEMS, true), fn ($q) => $q->where('tracks_stock', true))->orderBy('name')->limit(6)->get();
                if ($matches->count() > 1) {
                    return [['text' => 'Which one?', 'buttons' => array_merge(array_map(fn ($i) => [['text' => Str::limit($i->name.' ('.$i->unit.')', 40), 'data' => 'bf:i'.$i->id]], $matches->all()), [$this->cancelRow()])]];
                }
                if ($matches->count() === 1) {
                    $data['item'] = $matches->first()->getKey();
                    break;
                }
                if (in_array($flow->flow, self::STOCK_ITEMS, true)) {
                    return 'No stock item by that name. Example: Block ice';
                }
                $data['item'] = null;
                $data['description'] = mb_substr($text, 0, 200);
                break;

            case 'quantity':
            case 'counted':
                $value = $this->number($text, Num::QUANTITY, self::MAX_QUANTITY);
                if ($value === null || $value < 0 || ($flow->step === 'quantity' && $value === 0)) {
                    return 'Type the quantity as a number. Example: 12.5';
                }
                $data[$flow->step] = $value;
                break;

            case 'price':
                $value = $press === 'sp' && ($item = Item::query()->find($data['item'] ?? 0)) !== null && $item->sale_price !== null
                    ? Num::toInt((string) $item->sale_price, Num::MONEY)
                    : $this->number($text, Num::MONEY, self::MAX_PRICE);
                if ($value === null || $value < 0) {
                    return 'Type the price for one, in MVR. Example: 45.50';
                }
                // A total past what can be kept is a typing slip: asked again here, not lost at "Confirm"
                $room = self::MAX_TOTAL - array_sum(array_map(fn ($l) => Num::lineTotal((int) ($l['price'] ?? 0), (int) ($l['quantity'] ?? 0)), (array) ($data['lines'] ?? [])));
                if ($value > 0 && (int) ($data['quantity'] ?? 0) > intdiv($room * 1000, $value)) {
                    return 'That comes to more than MVR 999,999,999.99, too big to keep. Check the quantity, and type the price for one again. Example: 45.50';
                }
                $data['price'] = $value;
                break;

            case 'amount':
                if ($press === 'all' && ($owed = $this->owed($flow, $data)) > 0) {
                    $data['amount'] = $owed;
                    break;
                }
                $value = $this->number($text, Num::MONEY, self::MAX_AMOUNT);
                if ($value === null || $value <= 0) {
                    return 'Type the amount in MVR. Example: 1500';
                }
                $data['amount'] = $value;
                break;

            case 'paid':
            case 'account':
                // "Owe it" needs a person to owe: never for a cash sale
                if ($press === 'owe' && $flow->step === 'paid' && (($data['party'] ?? null) !== null || isset($data['new_party']))) {
                    $data['account'] = null;
                    break;
                }
                $account = $press !== null && str_starts_with($press, 'a') ? Account::query()->where('is_money', true)->find((int) substr($press, 1)) : null;
                if ($account === null) {
                    return 'Pick one of the buttons. Example: '.(Account::query()->where('is_money', true)->where('archived', false)->orderBy('sort')->value('name') ?? 'Cash');
                }
                $data['account'] = $account->getKey();
                break;

            case 'photo':
                if (isset($input['photo']) && $input['photo'] !== '') {
                    $data['photo'] = $input['photo'];
                    break;
                }
                if ($press === 'skip' || in_array(mb_strtolower((string) $text), ['skip', 'no'], true)) {
                    break;
                }

                return 'Send the receipt as a photo, or press Skip.';

            case 'asset':
                $asset = $press !== null && str_starts_with($press, 'as') ? Asset::query()->active()->find((int) substr($press, 2)) : null;
                if ($asset === null && $text !== null && $text !== '') {
                    $asset = Asset::query()->active()->where('name', 'like', '%'.$text.'%')->first();
                }
                if ($asset === null) {
                    return 'Pick the '.mb_strtolower($this->word('asset')).' from the buttons, or type its name. Example: '.(Asset::query()->active()->orderBy('name')->value('name') ?? 'Hiyala');
                }
                $data['asset'] = $asset->getKey();
                break;

            case 'crew':
                // Each press adds or takes away one person; "Done" goes on
                if ($press !== null && str_starts_with($press, 'w') && Party::query()->where('is_worker', true)->whereKey((int) substr($press, 1))->exists()) {
                    $id = (int) substr($press, 1);
                    $crew = array_map('intval', (array) ($data['crew'] ?? []));
                    $data['crew'] = in_array($id, $crew, true) ? array_values(array_diff($crew, [$id])) : array_values(array_merge($crew, [$id]));
                    $flow->data = $data;
                    $flow->save();

                    return [$this->question($flow)];
                }
                if ($press !== 'done') {
                    return 'Press the name of each one who took part, then Done. Example: '.(Party::query()->active()->where('is_worker', true)->orderBy('name')->value('name') ?? 'Hassan');
                }
                break;

            case 'trip':
                $trip = $press !== null && str_starts_with($press, 't') ? Trip::query()->where('status', 'open')->find((int) substr($press, 1)) : null;
                if ($trip === null && $text !== null && $text !== '') {
                    $trip = Trip::query()->where('status', 'open')->where('name', 'like', '%'.$text.'%')->latest('id')->first();
                }
                if ($trip === null) {
                    return 'Pick an open '.mb_strtolower($this->word('trip')).' from the buttons, or type its name. Example: '.(Trip::query()->where('status', 'open')->latest('started_on')->value('name') ?? today()->format('j M'));
                }
                $data['trip'] = $trip->getKey();
                break;

            case 'outitem':
                $item = $press !== null && str_starts_with($press, 'o') ? Item::query()->where('tracks_stock', true)->find((int) substr($press, 1)) : null;
                if ($item === null && $text !== null && $text !== '') {
                    $item = Item::query()->active()->where('tracks_stock', true)->where('name', 'like', '%'.$text.'%')->first();
                }
                if ($item === null) {
                    return 'Pick what came out from the buttons. Example: Tuna loin';
                }
                $data['outitem'] = $item->getKey();
                break;

            case 'outqty':
                $value = $this->number($text, Num::QUANTITY, self::MAX_QUANTITY);
                if ($value === null || $value <= 0) {
                    return 'Type the quantity as a number. Example: 12.5';
                }
                $data['outqty'] = $value;
                break;

            default:
                return 'Press Confirm to save it, or Cancel.';
        }
        $flow->data = $data;
        $flow->save();

        return null;
    }

    /** @return array{text: string, buttons: list<list<array{text: string, data?: string, url?: string}>>} */
    protected function question(TelegramFlow $flow): array
    {
        return BusinessContext::for((int) $flow->shop_id, function () use ($flow): array {
            $data = (array) $flow->data;
            $buttons = [];
            $supplierSide = in_array($flow->flow, ['bought', 'paid'], true);
            $text = match ($flow->step) {
                'party' => $flow->flow === 'paidworker' ? 'Which worker? Pick one, or type a name.' : ($supplierSide ? 'Which supplier? Pick one, or type a name.' : 'Which customer? Pick one, or type a name.'),
                'item' => match ($flow->flow) {
                    'count' => 'Which item did you count? Pick one, or type its name.',
                    'catch' => 'What was the '.mb_strtolower($this->word('output')).'? Pick the item.',
                    'processed' => 'What went in? Pick the item.',
                    default => (($data['lines'] ?? []) !== [] ? 'Line '.(count((array) $data['lines']) + 1).': what? ' : 'What? ').'Pick an item, or type what it was.',
                },
                'category' => 'What was it spent on?',
                'quantity' => (isset($data['description']) ? $this->notAnItem($flow->flow, (string) $data['description'])."\n" : '')
                    .'How much'.(($unit = $this->unit($data)) ? ' ('.$unit.')' : '').'? Type a number, like 12.5',
                'counted' => 'How much is really there'.(($unit = $this->unit($data)) ? ' ('.$unit.')' : '').'? The books say '.$this->booksSay($data).'.',
                'price' => 'Price for one, in MVR? Like 45.50',
                'amount' => 'How much, in MVR?',
                'paid' => 'Paid now, or owed?',
                'account' => $flow->flow === 'gotpaid' ? 'Paid into which account?' : 'Paid from which account?',
                'photo' => 'Send a photo of the receipt, or press Skip.',
                'asset' => 'Which '.mb_strtolower($this->word('asset')).'?',
                'crew' => 'Who took part in this '.mb_strtolower($this->word('trip')).'? Press each name, then Done.'.(($data['crew'] ?? []) !== [] ? ' '.$this->word('members').': '.Party::query()->whereIn('id', (array) $data['crew'])->orderBy('name')->pluck('name')->implode(', ').'.' : ''),
                'trip' => 'Which '.mb_strtolower($this->word('trip')).'?',
                'outitem' => 'What came out?',
                'outqty' => 'How much came out'.(($o = Item::query()->find($data['outitem'] ?? 0)) ? ' ('.$o->unit.')' : '').'?',
                default => $this->summary($flow),
            };

            if ($flow->step === 'party') {
                // The recent ones: those with the latest entries in the books, then the rest by name
                $parties = Party::query()->active()->pickable()->where(self::partyFlag($flow->flow), true)
                    ->orderByDesc(EntryLine::query()->selectRaw('MAX(biz_entry_lines.id)')->whereColumn('biz_entry_lines.party_id', 'biz_parties.id'))
                    ->orderBy('name')->limit(6)->get();
                foreach ($parties->chunk(2) as $pair) {
                    $buttons[] = $pair->map(fn (Party $p) => ['text' => Str::limit($p->name, 28), 'data' => 'bf:p'.$p->id])->values()->all();
                }
                if ($flow->flow === 'sold') {
                    $buttons[] = [['text' => 'Cash sale (no customer)', 'data' => 'bf:cash']];
                }
            } elseif ($flow->step === 'item') {
                // The recent ones first: last bought or sold (Bought, Sold), last moved in stock (the others)
                $recent = in_array($flow->flow, ['bought', 'sold'], true)
                    ? DocLine::query()->selectRaw('MAX(biz_doc_lines.id)')->whereColumn('biz_doc_lines.item_id', 'biz_items.id')
                    : StockMove::query()->selectRaw('MAX(biz_stock_moves.id)')->whereColumn('biz_stock_moves.item_id', 'biz_items.id');
                $items = Item::query()->active()->when(in_array($flow->flow, self::STOCK_ITEMS, true), fn ($q) => $q->where('tracks_stock', true))
                    ->orderByDesc($recent)->orderBy('name')->limit(8)->get();
                foreach ($items->chunk(2) as $pair) {
                    $buttons[] = $pair->map(fn (Item $i) => ['text' => Str::limit($i->name, 28), 'data' => 'bf:i'.$i->id])->values()->all();
                }
            } elseif ($flow->step === 'category') {
                foreach ($this->categories()->take(10)->chunk(2) as $pair) {
                    $buttons[] = $pair->map(fn (Account $a) => ['text' => Str::limit($a->name, 28), 'data' => 'bf:k'.$a->id])->values()->all();
                }
            } elseif ($flow->step === 'price' && $flow->flow === 'sold' && ($item = Item::query()->find($data['item'] ?? 0)) !== null && $item->sale_price !== null) {
                $buttons[] = [['text' => 'Sale price: '.Money::format((float) $item->sale_price), 'data' => 'bf:sp']];
            } elseif ($flow->step === 'amount' && ($owed = $this->owed($flow, $data)) > 0) {
                $buttons[] = [['text' => 'All of it: '.Money::format($owed / 100), 'data' => 'bf:all']];
            } elseif (in_array($flow->step, ['paid', 'account'], true)) {
                // Every cash and bank account the shop uses (two to a row when there are many)
                $accounts = Account::query()->where('is_money', true)->where('archived', false)->orderBy('sort')->limit(20)->get();
                foreach ($accounts->chunk($accounts->count() > 4 ? 2 : 1) as $row) {
                    $buttons[] = $row->map(fn (Account $account) => ['text' => ($flow->step === 'paid' ? 'Paid now: ' : '').$account->name, 'data' => 'bf:a'.$account->id])->values()->all();
                }
                $isCashSale = $flow->flow === 'sold' && ($data['party'] ?? null) === null && ! isset($data['new_party']);
                if ($flow->step === 'paid' && ! $isCashSale) {
                    $buttons[] = [['text' => $flow->flow === 'bought' ? 'Owe it (pay later)' : 'They owe it (pay later)', 'data' => 'bf:owe']];
                }
            } elseif ($flow->step === 'asset') {
                foreach (Asset::query()->active()->orderBy('name')->limit(8)->get()->chunk(2) as $pair) {
                    $buttons[] = $pair->map(fn (Asset $a) => ['text' => Str::limit($a->name, 28), 'data' => 'bf:as'.$a->id])->values()->all();
                }
            } elseif ($flow->step === 'crew') {
                $going = array_map('intval', (array) ($data['crew'] ?? []));
                foreach (Party::query()->active()->where('is_worker', true)->orderBy('name')->limit(12)->get()->chunk(2) as $pair) {
                    $buttons[] = $pair->map(fn (Party $p) => ['text' => (in_array((int) $p->id, $going, true) ? '✅ ' : '').Str::limit($p->name, 24), 'data' => 'bf:w'.$p->id])->values()->all();
                }
                $buttons[] = [['text' => 'Done', 'data' => 'bf:done']];
            } elseif ($flow->step === 'trip') {
                foreach (Trip::query()->with('asset')->where('status', 'open')->latest('started_on')->limit(6)->get() as $trip) {
                    $buttons[] = [['text' => Str::limit($trip->name.' · '.$trip->asset?->name, 40), 'data' => 'bf:t'.$trip->id]];
                }
            } elseif ($flow->step === 'outitem') {
                foreach (Item::query()->active()->where('tracks_stock', true)->whereKeyNot($data['item'] ?? 0)->orderBy('name')->limit(8)->get()->chunk(2) as $pair) {
                    $buttons[] = $pair->map(fn (Item $i) => ['text' => Str::limit($i->name, 28), 'data' => 'bf:o'.$i->id])->values()->all();
                }
            } elseif ($flow->step === 'photo') {
                $buttons[] = [['text' => 'Skip', 'data' => 'bf:skip']];
            } elseif ($flow->step === 'confirm') {
                $buttons[] = [['text' => '✅ Confirm', 'data' => 'bf:ok']];
                if ($this->mayAddLine($flow)) {
                    $buttons[] = [['text' => '➕ Add a line', 'data' => 'bf:more']];
                }
            }
            $buttons[] = $this->cancelRow();

            return ['text' => $text, 'buttons' => $buttons];
        });
    }

    /** The whole entry, before "Confirm". */
    protected function summary(TelegramFlow $flow): string
    {
        $data = (array) $flow->data;
        $party = isset($data['party']) && $data['party'] ? Party::query()->find($data['party'])?->name : ($data['new_party'] ?? null);
        $item = isset($data['item']) && $data['item'] ? Item::query()->find($data['item']) : null;
        $what = $item !== null ? $item->name : ($data['description'] ?? '');
        $account = isset($data['account']) && $data['account'] ? Account::query()->find($data['account'])?->name : null;
        $lines = ['Check, then press Confirm:', $this->name($flow->flow)];
        if (in_array($flow->flow, ['bought', 'sold'], true)) {
            $lines[] = ($flow->flow === 'bought' ? 'From: ' : 'To: ').($party ?? 'Cash sale').(isset($data['new_party']) ? ' (new)' : '');
            $docLines = $this->docLines($data);
            $warnings = [];
            foreach ($docLines as $line) {
                $lineItem = $line['item_id'] !== null ? Item::query()->find($line['item_id']) : null;
                $lines[] = ($lineItem !== null ? $lineItem->name : (string) $line['description']).': '.Num::plain($line['quantity'], Num::QUANTITY).($lineItem ? ' '.$lineItem->unit : '')
                    .' × '.Money::format($line['unit_price'] / 100).' = '.Money::format(Num::lineTotal($line['unit_price'], $line['quantity']) / 100);
                if ($lineItem === null) {
                    $warnings[] = $this->notAnItem($flow->flow, (string) $line['description']);
                }
            }
            // The totals as posting will make them, GST included where the shop and the item have it (DocService)
            try {
                $totals = app(DocService::class)->totals($docLines, $flow->flow === 'sold');
                if ($totals['gst'] > 0) {
                    $lines[] = 'GST: '.Money::format($totals['gst'] / 100);
                    $lines[] = 'Total with GST: '.Money::format($totals['total'] / 100);
                } elseif (count($docLines) > 1) {
                    $lines[] = 'Total: '.Money::format($totals['total'] / 100);
                }
                $lines[] = $account !== null ? 'Paid now '.($flow->flow === 'bought' ? 'from ' : 'into ').$account.': '.Money::format($totals['total'] / 100) : 'Paid: later';
            } catch (BooksException $e) {
                $lines[] = $account !== null ? 'Paid now '.($flow->flow === 'bought' ? 'from ' : 'into ').$account : 'Paid: later';
                $warnings[] = '⚠️ This cannot be saved as it is: '.$e->getMessage();
            }
            array_push($lines, ...$warnings);
        } elseif (in_array($flow->flow, ['paid', 'gotpaid', 'paidworker'], true)) {
            $lines[] = ($flow->flow === 'gotpaid' ? 'From: ' : 'To: ').$party;
            $lines[] = 'Amount: '.Money::format(((int) $data['amount']) / 100).' · '.$account;
        } elseif ($flow->flow === 'expense' || $flow->flow === 'tripexpense') {
            $lines[] = ($flow->flow === 'tripexpense' ? $this->word('trip').': '.Trip::query()->find($data['trip'] ?? 0)?->name."\n" : '').(string) Account::query()->find($data['category'] ?? 0)?->name.': '.Money::format(((int) $data['amount']) / 100).' from '.$account.(isset($data['photo']) ? ' · with the receipt' : '');
        } elseif ($flow->flow === 'newtrip') {
            $lines[] = (string) Asset::query()->find($data['asset'] ?? 0)?->name.', '.today()->format('j M');
            $lines[] = $this->word('members').': '.(($data['crew'] ?? []) === [] ? 'no one yet (add them on the website)' : Party::query()->whereIn('id', (array) $data['crew'])->orderBy('name')->pluck('name')->implode(', '));
        } elseif ($flow->flow === 'catch') {
            $lines[] = $this->word('trip').': '.Trip::query()->find($data['trip'] ?? 0)?->name;
            $lines[] = $what.': '.Num::plain((int) $data['quantity'], Num::QUANTITY).' '.$item?->unit.' × '.Money::format(((int) $data['price']) / 100).' = '.Money::format(Num::lineTotal((int) $data['price'], (int) $data['quantity']) / 100).', into your stock';
        } elseif ($flow->flow === 'settle') {
            $trip = Trip::query()->find($data['trip'] ?? 0);
            if ($trip !== null) {
                $f = app(TripService::class)->figures($trip);
                // What is settled must be what was shown here: Confirm passes this along (as the website's form does)
                $flow->data = ['expect' => TripService::fingerprint($f)] + $data;
                $flow->save();
                $lines[] = $trip->name.': income '.Money::format($f['income'] / 100).', expenses '.Money::format(($f['expenses'] + $f['carried_in']) / 100).', profit '.Money::format($f['profit'] / 100);
                if ($f['owner_cut'] > 0) {
                    $lines[] = 'Owner\'s cut: '.Money::format($f['owner_cut'] / 100);
                }
                foreach ($trip->members()->with('party')->get() as $member) {
                    $lines[] = '• '.($member->party_id !== null ? $member->party->name : $trip->asset?->name).' ('.(float) $member->units.'): '.Money::format(($f['shares'][$member->id] ?? 0) / 100);
                }
                $lines[] = $f['profit'] < 0 ? ($trip->loss_rule === 'carry' ? 'A loss: carried into the next '.mb_strtolower($this->word('trip')).'.' : 'A loss: the owner carries it.') : 'It cannot be changed after this.';
            }
        } elseif ($flow->flow === 'processed') {
            $out = Item::query()->find($data['outitem'] ?? 0);
            $lines[] = 'In: '.$what.' '.Num::plain((int) $data['quantity'], Num::QUANTITY).' '.$item?->unit;
            $lines[] = 'Out: '.$out?->name.' '.Num::plain((int) $data['outqty'], Num::QUANTITY).' '.$out?->unit;
        } else {
            $lines[] = $what.': counted '.Num::plain((int) $data['counted'], Num::QUANTITY).' '.$item?->unit.' (the books say '.$this->booksSay($data).')';
        }

        return implode("\n", $lines);
    }

    /** @return list<array{text: string, buttons: list<list<array{text: string, data?: string, url?: string}>>}> */
    protected function confirm(TelegramFlow $flow): array
    {
        [$feature, $route] = self::FLOWS[$flow->flow];
        // An expense's receipt is fetched first: a photo Telegram does not hand over is asked for again, nothing saved
        $receipt = null;
        $data = (array) $flow->data;
        if ($flow->flow === 'expense' && isset($data['photo'])) {
            $receipt = $this->download((string) $data['photo']);
            if ($receipt === null) {
                unset($data['photo']);
                $flow->forceFill(['step' => 'photo', 'data' => $data, 'misses' => 0, 'expires_at' => now()->addMinutes(self::MINUTES)])->save();

                return [$this->say('iruali could not get the receipt photo from Telegram, so nothing is saved yet. Send the photo again, or press Skip to save it without one.'), $this->question($flow)];
            }
        }
        try {
            // Claimed: only the request whose delete removed the entry saves it, so two taps on "Confirm" post once
            if (TelegramFlow::query()->whereKey($flow->getKey())->delete() !== 1) {
                return [$this->say('That entry was already sent with your first press of Confirm: see the answer to it.')];
            }
            $shop = User::query()->find($flow->shop_id);
            if ($shop === null || ! BusinessAccess::on($shop, $feature)) {
                return [$this->say('This is read-only for your shop now. Nothing was saved.')];
            }
            $actor = $this->actions->shopActor($flow->from_id, (int) $flow->shop_id, $route);
            if ($actor === null) {
                return [$this->say('Your role in the shop cannot do this any more. Nothing was saved.')];
            }
            try {
                // One transaction: a refused entry leaves nothing behind, not even the new person typed for it.
                // Sold posts in the invoice's own transaction: a GST-registered shop's number is taken first in
                // it, before anything is read (GstService::lockCounter()), and post() removes the new person itself
                $said = BusinessContext::for($shop, fn () => $flow->flow === 'sold' ? $this->post($flow, $actor, $receipt) : DB::transaction(fn () => $this->post($flow, $actor, $receipt)));
            } catch (BooksException $e) {
                return [$this->say('Not saved: '.$e->getMessage())];
            } catch (Throwable $e) {
                report($e);

                return [$this->say('Not saved: something went wrong on iruali\'s side, and nothing was saved. Try again, or use the website.')];
            }

            return [$this->say($said)];
        } finally {
            if ($receipt !== null) {
                @unlink($receipt->getRealPath());
            }
        }
    }

    /** What "Confirm" saves: the same service call the website makes. */
    protected function post(TelegramFlow $flow, User $actor, ?UploadedFile $receipt = null): string
    {
        $data = (array) $flow->data;
        $books = app(Books::class);
        $account = isset($data['account']) && $data['account'] ? Account::query()->where('is_money', true)->find($data['account']) : null;
        $party = isset($data['party']) && $data['party'] ? Party::query()->find($data['party']) : null;
        // Sold makes its new person once its lines are priced, just before the invoice (below)
        if ($party === null && isset($data['new_party']) && $flow->flow !== 'sold') {
            $party = Party::query()->create(['name' => $data['new_party'], 'is_supplier' => $flow->flow === 'bought']);
        }
        switch ($flow->flow) {
            case 'bought':
            case 'sold':
                // Paid now is paid in full: the total as DocService works it out, GST included (no second copy of the rule)
                $lines = $this->docLines($data);
                $paidNow = $account ? ['paid' => app(DocService::class)->totals($lines, $flow->flow === 'sold')['total'], 'account' => $account] : null;
                if ($flow->flow === 'bought') {
                    $doc = app(DocService::class)->purchase($party ?? throw new BooksException('Pick a supplier.'), today(), $lines, null, null, null, $paidNow, $actor);

                    return 'Saved: purchase '.$doc->number.', '.Money::format($doc->totalLaari() / 100).($doc->openLaari() > 0 ? ' (owed)' : ' (paid)').'. '.route('seller.business.purchases.show', $doc);
                }
                $new = $party === null && isset($data['new_party']);
                if ($new) {
                    $party = Party::query()->create(['name' => $data['new_party'], 'is_customer' => true]);
                }
                try {
                    $doc = app(DocService::class)->sale($party, today(), $lines, null, null, $paidNow, false, $actor);
                } catch (Throwable $e) {
                    if ($new) {
                        $party->delete(); // typed for this entry only: a refused sale leaves no one behind
                    }
                    throw $e;
                }

                return 'Saved: invoice '.$doc->number.', '.Money::format($doc->totalLaari() / 100).($doc->openLaari() > 0 ? ' (owed)' : ' (paid)').'. Share it: '.route('seller.business.invoices.show', $doc);
            case 'paid':
            case 'gotpaid':
                app(PaymentService::class)->record($party ?? throw new BooksException('Pick the person.'), $flow->flow === 'paid' ? 'out' : 'in', (int) $data['amount'], today(),
                    $account ?? throw new BooksException('Pick the account.'), 'cash', 'Telegram', null, [], $actor);
                // Only what is owed on the supplier's bills (or the customer's invoices): not wages, shares or other accounts
                $left = $flow->flow === 'paid' ? -$books->partyBalanceIn('payable', $party) : $books->partyBalanceIn('receivable', $party);

                return 'Saved: '.Money::format(((int) $data['amount']) / 100).($flow->flow === 'paid' ? ' paid to ' : ' from ').$party->name.'. Still owed: '.Money::format(max(0, $left) / 100).'.';
            case 'paidworker':
                $worker = $party !== null && $party->is_worker ? $party : throw new BooksException('Pick one of your workers.');
                app(PaymentService::class)->record($worker, 'out', (int) $data['amount'], today(), $account ?? throw new BooksException('Pick the account.'), 'cash', 'Telegram', null, [], $actor, 'wages_owed');
                $owed = app(\App\Business\Services\WorkerService::class)->wagesOwed($worker);

                return 'Saved: '.Money::format(((int) $data['amount']) / 100).' paid to '.$worker->name.'. '.($owed < 0 ? 'Advance they owe back: '.Money::format(-$owed / 100).'.' : 'Wages still owed: '.Money::format($owed / 100).'.');
            case 'newtrip':
                $asset = Asset::query()->findOrFail($data['asset']);
                $crew = array_fill_keys(array_map('intval', (array) ($data['crew'] ?? [])), 'crew');
                $trip = app(TripService::class)->start($asset, today()->format('j M'), today(), $crew, null, null, $actor);

                return 'Saved: '.mb_strtolower($this->word('trip')).' '.$trip->name.' with '.$asset->name.'. Add expenses and the '.mb_strtolower($this->word('output')).' as you go. '.route('seller.business.trips.show', $trip);
            case 'tripexpense':
                $trip = Trip::query()->findOrFail($data['trip']);
                $category = Account::query()->where('type', 'expense')->findOrFail($data['category']);
                app(TripService::class)->expense($trip, $category, (int) $data['amount'], today(), $account, null, 'Telegram', $actor);

                return 'Saved: '.$category->name.' '.Money::format(((int) $data['amount']) / 100).' for '.$trip->name.'.';
            case 'catch':
                $trip = Trip::query()->findOrFail($data['trip']);
                $item = Item::query()->findOrFail($data['item']);
                app(TripService::class)->output($trip, $item, '', (int) $data['quantity'], (int) $data['price'], 'stock', null, $actor);

                return 'Saved: '.Num::plain((int) $data['quantity'], Num::QUANTITY).' '.$item->unit.' of '.$item->name.' from '.$trip->name.'.';
            case 'settle':
                $trip = app(TripService::class)->settle(Trip::query()->findOrFail($data['trip']), $actor, isset($data['expect']) ? (string) $data['expect'] : null);

                return 'Settled: '.$trip->name.', profit '.Money::format(((float) $trip->profit)).'. The shares are owed to the '.mb_strtolower($this->word('members')).'. Sheet: '.route('seller.business.trips.sheet', $trip);
            case 'processed':
                $in = Item::query()->findOrFail($data['item']);
                $out = Item::query()->findOrFail($data['outitem']);
                $batch = app(\App\Business\Services\ProcessingService::class)->post(today(), [['item' => $in, 'quantity' => (int) $data['quantity']]], [['item' => $out, 'quantity' => (int) $data['outqty']]], [], 'weight', 'Telegram', $actor);

                return 'Saved: batch #'.$batch->getKey().', '.(\App\Business\Services\ProcessingService::yield($batch->load('lines')) ?? 0).'% yield.';
            case 'expense':
                $category = Account::query()->where('type', 'expense')->findOrFail($data['category']);
                app(MoneyService::class)->expense($category, (int) $data['amount'], today(), $account, null, false, 'Telegram', $receipt, null, $actor);

                return 'Saved: '.$category->name.', '.Money::format(((int) $data['amount']) / 100).($receipt !== null ? ', with the receipt.' : '.');
            default:
                $item = Item::query()->findOrFail($data['item']);
                $difference = (int) $data['counted'] - Num::toInt((string) $item->stock_qty, Num::QUANTITY);
                if ($difference === 0) {
                    return 'No change: '.$item->name.' matches the books.';
                }
                // An adjustment with the reason, so it is undone on the item's page like any other
                app(StockService::class)->adjust($item, $difference, 'Counted on Telegram', today(), null, 'adjust', $actor);

                return 'Saved: '.$item->name.' is now '.Num::plain((int) $data['counted'], Num::QUANTITY).' '.$item->unit.' ('.($difference > 0 ? '+' : '').Num::plain($difference, Num::QUANTITY).').';
        }
    }

    // ---- Helpers ------------------------------------------------------------------------------------

    /** @return list<array{text: string, buttons: list<list<array{text: string, data?: string, url?: string}>>}> */
    protected function cancel(TelegramFlow $flow): array
    {
        $flow->delete();

        return [$this->say('Cancelled. Nothing was saved.')];
    }

    /** @return list<array{text: string, data: string}> */
    protected function cancelRow(): array
    {
        return [['text' => '✖ Cancel', 'data' => 'bf:c']];
    }

    /** @return array{text: string, buttons: list<list<array{text: string, data?: string, url?: string}>>} */
    protected function say(string $text): array
    {
        return ['text' => $text, 'buttons' => []];
    }

    /** A typed number at a scale ("1,250.50" → 125050 at 2), or null when it is not one or is more than $max. */
    protected function number(?string $text, int $scale, int $max): ?int
    {
        $clean = str_replace([',', ' ', 'MVR', 'mvr', 'Rf', 'rf'], '', (string) $text);
        if (! preg_match('/^\d{1,9}(\.\d{1,'.$scale.'})?$/', $clean)) {
            return null;
        }
        $value = Num::toInt($clean, $scale);

        return $value > $max * 10 ** $scale ? null : $value;
    }

    /** @return Collection<int, Account> what an expense can be for */
    protected function categories(): Collection
    {
        return Account::query()->spendable()->orderBy('sort')->get();
    }

    /** @param array<string, mixed> $data */
    protected function unit(array $data): ?string
    {
        return isset($data['item']) && $data['item'] ? Item::query()->find($data['item'])?->unit : null;
    }

    /** @param array<string, mixed> $data */
    protected function booksSay(array $data): string
    {
        $item = isset($data['item']) && $data['item'] ? Item::query()->find($data['item']) : null;

        return $item ? Num::plain(Num::toInt((string) $item->stock_qty, Num::QUANTITY), Num::QUANTITY).' '.$item->unit : '0';
    }

    /**
     * What the person owes (paid: the shop owes the supplier; gotpaid: the customer owes the shop), in laari.
     *
     * @param  array<string, mixed>  $data
     */
    protected function owed(TelegramFlow $flow, array $data): int
    {
        $party = isset($data['party']) && $data['party'] ? Party::query()->find($data['party']) : null;
        if ($party === null || ! in_array($flow->flow, ['paid', 'gotpaid', 'paidworker'], true)) {
            return 0;
        }
        if ($flow->flow === 'paidworker') {
            return app(\App\Business\Services\WorkerService::class)->wagesOwed($party);
        }

        // Only what is owed on bills (or invoices): a supplier who is also a worker is not paid their wages here
        return $flow->flow === 'paid' ? -app(Books::class)->partyBalanceIn('payable', $party) : app(Books::class)->partyBalanceIn('receivable', $party);
    }

    /**
     * Bought's or Sold's lines as DocService takes them: those kept with "Add a line", then the one entered last.
     * GST follows the item's own "GST applies" (the shop's registration is DocService's to apply); something
     * typed that is not an item has GST, as a new line on the website starts with it.
     *
     * @param  array<string, mixed>  $data
     * @return list<array{item_id: ?int, description: ?string, quantity: int, unit_price: int, gst: bool}>
     */
    protected function docLines(array $data): array
    {
        $out = [];
        foreach (array_merge((array) ($data['lines'] ?? []), [['item' => $data['item'] ?? null, 'description' => $data['description'] ?? null, 'quantity' => $data['quantity'] ?? 0, 'price' => $data['price'] ?? 0]]) as $line) {
            $item = isset($line['item']) && $line['item'] ? Item::query()->find((int) $line['item']) : null;
            $out[] = [
                'item_id' => $item?->getKey(),
                'description' => $item === null ? (string) ($line['description'] ?? '') : null,
                'quantity' => (int) ($line['quantity'] ?? 0),
                'unit_price' => (int) ($line['price'] ?? 0),
                'gst' => $item === null || (bool) $item->gst_applies,
            ];
        }

        return $out;
    }

    /** Said when what was typed for Bought or Sold is not one of the shop's items. */
    protected function notAnItem(string $flow, string $words): string
    {
        return '"'.Str::limit($words, 40).'" is not one of your items: '.($flow === 'bought' ? 'it is booked as an expense, not stock.' : 'no stock is taken out for it.')
            .' If that is a typing slip, press Cancel and start again.';
    }

    /** A word for the shop's kind of business (config/business.php): word('trip') is "Trip", "Harvest", "Job"... */
    protected function word(string $key): string
    {
        return Setting::current()?->word($key) ?? (string) config('business.kinds.other.words.'.$key, $key);
    }

    /** A flow's name, the trip flows in the shop's own words ("New harvest", "Crop"). */
    protected function name(string $flow): string
    {
        return match ($flow) {
            'newtrip' => 'New '.mb_strtolower($this->word('trip')),
            'tripexpense' => $this->word('trip').' expense',
            'catch' => $this->word('output'),
            default => self::NAMES[$flow],
        };
    }

    /** The people each flow is for: workers (Paid a worker), suppliers (Bought, Paid a supplier) or customers. */
    protected static function partyFlag(string $flow): string
    {
        return match ($flow) {
            'paidworker' => 'is_worker',
            'bought', 'paid' => 'is_supplier',
            default => 'is_customer',
        };
    }

    /**
     * People whose name has the typed words: those marked for this flow first (suppliers for Bought and Paid a
     * supplier, customers for Sold and Got paid), anyone else only when none of those matches, as the website
     * takes any person there. Paid a worker finds workers only.
     *
     * @return Collection<int, Party>
     */
    protected function partiesNamed(string $flow, string $text): Collection
    {
        $named = fn () => Party::query()->active()->pickable()->where('name', 'like', '%'.$text.'%')->orderBy('name')->limit(6);
        $marked = $named()->where(self::partyFlag($flow), true)->get();

        return $marked->isNotEmpty() || $flow === 'paidworker' ? $marked : $named()->get();
    }

    /** A Telegram photo as an upload (the caller removes the file). */
    protected function download(string $fileId): ?UploadedFile
    {
        $bytes = $this->telegram->download($fileId);
        if ($bytes === null) {
            return null;
        }
        $tmp = (string) tempnam(sys_get_temp_dir(), 'tgr');
        file_put_contents($tmp, $bytes);

        return new UploadedFile($tmp, 'receipt.jpg', 'image/jpeg', null, true);
    }
}
