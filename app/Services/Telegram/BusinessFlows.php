<?php

namespace App\Services\Telegram;

use App\Business\Billing\BusinessAccess;
use App\Business\Models\Account;
use App\Business\Models\Item;
use App\Business\Models\Party;
use App\Business\Models\Setting;
use App\Business\Services\Books;
use App\Business\Services\BooksException;
use App\Business\Services\DocService;
use App\Business\Services\MoneyService;
use App\Business\Services\PaymentService;
use App\Business\Services\StockService;
use App\Business\Support\BusinessContext;
use App\Business\Support\Num;
use App\Models\TelegramFlow;
use App\Models\TelegramLink;
use App\Models\User;
use App\Services\Telegram;
use App\Support\Money;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Business tools on Telegram, guided (docs/BUSINESS_TOOLS_BUILD.md, part 7): Bought, Sold, Paid a
 * supplier, Got paid, Expense and Count; Paid a worker (part 11). One flow per chat asks one thing at a time, with buttons
 * where it can, shows the whole entry and posts only on "Confirm", through the same service call
 * the website makes. "Cancel" at every step. An answer that does not fit is asked again once, with
 * an example; a second one stops the flow. The person is checked with TelegramActions::shopActor()
 * against the website's own route, at the start and again at "Confirm". Forgotten after 30 minutes.
 */
class BusinessFlows
{
    public const MINUTES = 30;

    /** flow => [Business tools feature, the website route it stands for, its steps] */
    public const FLOWS = [
        'bought' => ['buying', 'seller.business.purchases.store', ['party', 'item', 'quantity', 'price', 'paid', 'confirm']],
        'sold' => ['selling', 'seller.business.invoices.store', ['party', 'item', 'quantity', 'price', 'paid', 'confirm']],
        'paid' => ['buying', 'seller.business.supplier-payments.store', ['party', 'amount', 'account', 'confirm']],
        'gotpaid' => ['selling', 'seller.business.customer-payments.store', ['party', 'amount', 'account', 'confirm']],
        'expense' => ['money', 'seller.business.expenses.store', ['category', 'amount', 'account', 'photo', 'confirm']],
        'count' => ['stock', 'seller.business.items.adjust', ['item', 'counted', 'confirm']],
        'paidworker' => ['staff', 'seller.business.workers.pay', ['party', 'amount', 'account', 'confirm']],
    ];

    public const NAMES = ['bought' => 'Bought', 'sold' => 'Sold', 'paid' => 'Paid a supplier', 'gotpaid' => 'Got paid', 'expense' => 'Expense', 'count' => 'Count', 'paidworker' => 'Paid a worker'];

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
        $link = $links->first(fn (TelegramLink $l) => in_array($l->scope, TelegramLink::SHOP_SCOPES, true) && $l->shop && BusinessAccess::readable($l->shop, $feature));
        if (! $link instanceof TelegramLink || ! $link->shop) {
            return null;
        }
        if (! BusinessAccess::on($link->shop, $feature)) {
            return [$this->say(ucfirst((string) config('business.features.'.$feature.'.name')).' is read-only for your shop now: nothing can be added. The shop\'s owner can see why in Seller Centre → Business tools.')];
        }
        if ($this->actions->shopActor($from, (int) $link->shop_id, $route) === null) {
            return [$this->say('Your role in the shop cannot do this. Ask the shop\'s owner.')];
        }
        if (BusinessContext::for($link->shop, fn () => Setting::current()) === null) {
            return [$this->say('Set up Business tools first: '.route('seller.business.setup'))];
        }
        TelegramFlow::query()->where('chat_id', $chatId)->delete();
        $row = TelegramFlow::query()->create([
            'chat_id' => $chatId, 'from_id' => $from, 'shop_id' => $link->shop_id, 'flow' => $flow,
            'step' => self::FLOWS[$flow][2][0], 'data' => [], 'expires_at' => now()->addMinutes(self::MINUTES),
        ]);

        return [$this->say(self::NAMES[$flow].': '.'press Cancel at any time.'), $this->question($row)];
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
     * A photo sent while a flow is in progress (an expense's receipt).
     *
     * @param  array<string, mixed>  $message
     * @return list<array{text: string, buttons: list<list<array{text: string, data?: string, url?: string}>>}>|null null: not for the flow
     */
    public function photo(TelegramFlow $flow, array $message, string $from): ?array
    {
        if ($flow->step !== 'photo' || $flow->from_id !== $from) {
            return null;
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

        return $this->answer($flow, ['press' => $value]);
    }

    // ---- Steps --------------------------------------------------------------------------------------

    /**
     * @param  array{text?: string, press?: string, photo?: string}  $input
     * @return list<array{text: string, buttons: list<list<array{text: string, data?: string, url?: string}>>}>
     */
    protected function answer(TelegramFlow $flow, array $input): array
    {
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
                if ($press !== null && str_starts_with($press, 'p') && ($party = Party::query()->find((int) substr($press, 1))) !== null) {
                    $data['party'] = $party->getKey();
                    break;
                }
                if ($text === null || $text === '') {
                    return 'Pick one of the buttons, or type a name. Example: Ali Boat';
                }
                $matches = Party::query()->active()->where('name', 'like', '%'.$text.'%')->orderBy('name')->limit(6)->get();
                if ($matches->count() > 1) {
                    return [['text' => 'Which one?', 'buttons' => array_merge(array_map(fn ($p) => [['text' => Str::limit($p->name, 40), 'data' => 'bf:p'.$p->id]], $matches->all()), [$this->cancelRow()])]];
                }
                if ($matches->count() === 1) {
                    $data['party'] = $matches->first()->getKey();
                    break;
                }
                if (in_array($flow->flow, ['paid', 'gotpaid', 'paidworker'], true)) {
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
                if ($press !== null && str_starts_with($press, 'i') && ($item = Item::query()->find((int) substr($press, 1))) !== null) {
                    $data['item'] = $item->getKey();
                    break;
                }
                if ($text === null || $text === '') {
                    return 'Pick an item, or type its name. Example: Block ice';
                }
                $matches = Item::query()->active()->where('name', 'like', '%'.$text.'%')->when($flow->flow === 'count', fn ($q) => $q->where('tracks_stock', true))->orderBy('name')->limit(6)->get();
                if ($matches->count() > 1) {
                    return [['text' => 'Which one?', 'buttons' => array_merge(array_map(fn ($i) => [['text' => Str::limit($i->name.' ('.$i->unit.')', 40), 'data' => 'bf:i'.$i->id]], $matches->all()), [$this->cancelRow()])]];
                }
                if ($matches->count() === 1) {
                    $data['item'] = $matches->first()->getKey();
                    break;
                }
                if ($flow->flow === 'count') {
                    return 'No stock item by that name. Example: Block ice';
                }
                $data['item'] = null;
                $data['description'] = mb_substr($text, 0, 200);
                break;

            case 'quantity':
            case 'counted':
                $value = $this->number($text, Num::QUANTITY);
                if ($value === null || $value < 0 || ($flow->step === 'quantity' && $value === 0)) {
                    return 'Type the quantity as a number. Example: 12.5';
                }
                $data[$flow->step] = $value;
                break;

            case 'price':
                if ($press === 'sp' && ($item = Item::query()->find($data['item'] ?? 0)) !== null && $item->sale_price !== null) {
                    $data['price'] = Num::toInt((string) $item->sale_price, Num::MONEY);
                    break;
                }
                $value = $this->number($text, Num::MONEY);
                if ($value === null || $value < 0) {
                    return 'Type the price for one, in MVR. Example: 45.50';
                }
                $data['price'] = $value;
                break;

            case 'amount':
                if ($press === 'all' && ($owed = $this->owed($flow, $data)) > 0) {
                    $data['amount'] = $owed;
                    break;
                }
                $value = $this->number($text, Num::MONEY);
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
                    return 'Pick one of the buttons.';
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
                'item' => $flow->flow === 'count' ? 'Which item did you count? Pick one, or type its name.' : 'What? Pick an item, or type what it was.',
                'category' => 'What was it spent on?',
                'quantity' => 'How much'.(($unit = $this->unit($data)) ? ' ('.$unit.')' : '').'? Type a number, like 12.5',
                'counted' => 'How much is really there'.(($unit = $this->unit($data)) ? ' ('.$unit.')' : '').'? The books say '.$this->booksSay($data).'.',
                'price' => 'Price for one, in MVR? Like 45.50',
                'amount' => 'How much, in MVR?',
                'paid' => 'Paid now, or owed?',
                'account' => $flow->flow === 'gotpaid' ? 'Paid into which account?' : 'Paid from which account?',
                'photo' => 'Send a photo of the receipt, or press Skip.',
                default => $this->summary($flow),
            };

            if ($flow->step === 'party') {
                $parties = Party::query()->active()->where($flow->flow === 'paidworker' ? 'is_worker' : ($supplierSide ? 'is_supplier' : 'is_customer'), true)->latest('updated_at')->limit(6)->get();
                foreach ($parties->chunk(2) as $pair) {
                    $buttons[] = $pair->map(fn (Party $p) => ['text' => Str::limit($p->name, 28), 'data' => 'bf:p'.$p->id])->values()->all();
                }
                if ($flow->flow === 'sold') {
                    $buttons[] = [['text' => 'Cash sale (no customer)', 'data' => 'bf:cash']];
                }
            } elseif ($flow->step === 'item') {
                $items = Item::query()->active()->when($flow->flow === 'count', fn ($q) => $q->where('tracks_stock', true))->orderBy('name')->limit(8)->get();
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
                foreach (Account::query()->where('is_money', true)->where('archived', false)->orderBy('sort')->limit(4)->get() as $account) {
                    $buttons[] = [['text' => ($flow->step === 'paid' ? 'Paid now: ' : '').$account->name, 'data' => 'bf:a'.$account->id]];
                }
                $isCashSale = $flow->flow === 'sold' && ($data['party'] ?? null) === null && ! isset($data['new_party']);
                if ($flow->step === 'paid' && ! $isCashSale) {
                    $buttons[] = [['text' => $flow->flow === 'bought' ? 'Owe it (pay later)' : 'They owe it (pay later)', 'data' => 'bf:owe']];
                }
            } elseif ($flow->step === 'photo') {
                $buttons[] = [['text' => 'Skip', 'data' => 'bf:skip']];
            } elseif ($flow->step === 'confirm') {
                $buttons[] = [['text' => '✅ Confirm', 'data' => 'bf:ok']];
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
        $lines = ['Check, then press Confirm:', self::NAMES[$flow->flow]];
        if (in_array($flow->flow, ['bought', 'sold'], true)) {
            $total = Num::lineTotal((int) ($data['price'] ?? 0), (int) ($data['quantity'] ?? 0));
            $lines[] = ($flow->flow === 'bought' ? 'From: ' : 'To: ').($party ?? 'Cash sale').(isset($data['new_party']) ? ' (new)' : '');
            $lines[] = $what.': '.Num::plain((int) $data['quantity'], Num::QUANTITY).($item ? ' '.$item->unit : '').' × '.Money::format(((int) $data['price']) / 100).' = '.Money::format($total / 100).(DocService::gstBasis() > 0 ? ' (before GST)' : '');
            $lines[] = $account !== null ? 'Paid now from/into: '.$account : 'Paid: later';
        } elseif (in_array($flow->flow, ['paid', 'gotpaid', 'paidworker'], true)) {
            $lines[] = ($flow->flow === 'gotpaid' ? 'From: ' : 'To: ').$party;
            $lines[] = 'Amount: '.Money::format(((int) $data['amount']) / 100).' · '.$account;
        } elseif ($flow->flow === 'expense') {
            $lines[] = (string) Account::query()->find($data['category'] ?? 0)?->name.': '.Money::format(((int) $data['amount']) / 100).' from '.$account.(isset($data['photo']) ? ' · with the receipt' : '');
        } else {
            $lines[] = $what.': counted '.Num::plain((int) $data['counted'], Num::QUANTITY).' '.$item?->unit.' (the books say '.$this->booksSay($data).')';
        }

        return implode("\n", $lines);
    }

    /** @return list<array{text: string, buttons: list<list<array{text: string, data?: string, url?: string}>>}> */
    protected function confirm(TelegramFlow $flow): array
    {
        [$feature, $route] = self::FLOWS[$flow->flow];
        $shop = User::query()->find($flow->shop_id);
        $flow->delete();
        if ($shop === null || ! BusinessAccess::on($shop, $feature)) {
            return [$this->say('This is read-only for your shop now. Nothing was saved.')];
        }
        $actor = $this->actions->shopActor($flow->from_id, (int) $flow->shop_id, $route);
        if ($actor === null) {
            return [$this->say('Your role in the shop cannot do this any more. Nothing was saved.')];
        }
        try {
            $said = BusinessContext::for($shop, fn () => $this->post($flow, $actor));
        } catch (BooksException $e) {
            return [$this->say('Not saved: '.$e->getMessage())];
        }

        return [$this->say($said)];
    }

    /** What "Confirm" saves: the same service call the website makes. */
    protected function post(TelegramFlow $flow, User $actor): string
    {
        $data = (array) $flow->data;
        $books = app(Books::class);
        $account = isset($data['account']) && $data['account'] ? Account::query()->where('is_money', true)->find($data['account']) : null;
        $party = isset($data['party']) && $data['party'] ? Party::query()->find($data['party']) : null;
        if ($party === null && isset($data['new_party'])) {
            $party = Party::query()->create(['name' => $data['new_party'], 'is_supplier' => $flow->flow === 'bought', 'is_customer' => $flow->flow === 'sold']);
        }
        $line = ['item_id' => $data['item'] ?? null, 'description' => $data['description'] ?? null, 'quantity' => (int) ($data['quantity'] ?? 0), 'unit_price' => (int) ($data['price'] ?? 0)];

        switch ($flow->flow) {
            case 'bought':
                $line['gst'] = true;
                $total = Num::lineTotal($line['unit_price'], $line['quantity']);
                $doc = app(DocService::class)->purchase($party ?? throw new BooksException('Pick a supplier.'), today(), [$line], null, null, null,
                    $account ? ['paid' => $total + (DocService::gstBasis() > 0 ? Num::divideRounded($total * DocService::gstBasis(), 10000) : 0), 'account' => $account] : null, $actor);

                return 'Saved: purchase '.$doc->number.', '.Money::format($doc->totalLaari() / 100).($doc->openLaari() > 0 ? ' (owed)' : ' (paid)').'. '.route('seller.business.purchases.show', $doc);
            case 'sold':
                $line['gst'] = true;
                $total = Num::lineTotal($line['unit_price'], $line['quantity']);
                $doc = app(DocService::class)->sale($party, today(), [$line], null, null,
                    $account ? ['paid' => $total + (DocService::gstBasis() > 0 ? Num::divideRounded($total * DocService::gstBasis(), 10000) : 0), 'account' => $account] : null, false, $actor);

                return 'Saved: invoice '.$doc->number.', '.Money::format($doc->totalLaari() / 100).($doc->openLaari() > 0 ? ' (owed)' : ' (paid)').'. Share it: '.route('seller.business.invoices.show', $doc);
            case 'paid':
            case 'gotpaid':
                app(PaymentService::class)->record($party ?? throw new BooksException('Pick the person.'), $flow->flow === 'paid' ? 'out' : 'in', (int) $data['amount'], today(),
                    $account ?? throw new BooksException('Pick the account.'), 'cash', 'Telegram', null, [], $actor);
                $left = $flow->flow === 'paid' ? -$books->partyBalance($party) : $books->partyBalance($party);

                return 'Saved: '.Money::format(((int) $data['amount']) / 100).($flow->flow === 'paid' ? ' paid to ' : ' from ').$party->name.'. Still owed: '.Money::format(max(0, $left) / 100).'.';
            case 'paidworker':
                $worker = $party ?? throw new BooksException('Pick the worker.');
                app(PaymentService::class)->record($worker, 'out', (int) $data['amount'], today(), $account ?? throw new BooksException('Pick the account.'), 'cash', 'Telegram', null, [], $actor, 'wages_owed');
                $owed = app(\App\Business\Services\WorkerService::class)->wagesOwed($worker);

                return 'Saved: '.Money::format(((int) $data['amount']) / 100).' paid to '.$worker->name.'. '.($owed < 0 ? 'Advance they owe back: '.Money::format(-$owed / 100).'.' : 'Wages still owed: '.Money::format($owed / 100).'.');
            case 'expense':
                $category = Account::query()->where('type', 'expense')->findOrFail($data['category']);
                $receipt = isset($data['photo']) ? $this->download((string) $data['photo']) : null;
                try {
                    app(MoneyService::class)->expense($category, (int) $data['amount'], today(), $account, null, false, 'Telegram', $receipt, null, $actor);
                } finally {
                    if ($receipt !== null) {
                        @unlink($receipt->getRealPath());
                    }
                }

                return 'Saved: '.$category->name.', '.Money::format(((int) $data['amount']) / 100).'.';
            default:
                $item = Item::query()->findOrFail($data['item']);
                $difference = (int) $data['counted'] - Num::toInt((string) $item->stock_qty, Num::QUANTITY);
                if ($difference === 0) {
                    return 'No change: '.$item->name.' matches the books.';
                }
                app(StockService::class)->adjust($item, $difference, 'Counted on Telegram', today(), null, 'count', $actor);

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

    /** A typed number at a scale ("1,250.50" → 125050 at 2), or null when it is not one. */
    protected function number(?string $text, int $scale): ?int
    {
        $clean = str_replace([',', ' ', 'MVR', 'mvr', 'Rf', 'rf'], '', (string) $text);
        if (! preg_match('/^\d{1,9}(\.\d{1,'.$scale.'})?$/', $clean)) {
            return null;
        }

        return Num::toInt($clean, $scale);
    }

    /** @return Collection<int, Account> what an expense can be for */
    protected function categories(): Collection
    {
        return Account::query()->where('type', 'expense')->whereNotIn('key', ['cogs', 'stock_change', 'shares'])->where('archived', false)->orderBy('sort')->get();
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
        $balance = app(Books::class)->partyBalance($party);

        return $flow->flow === 'paid' ? -$balance : $balance;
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
