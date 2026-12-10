<?php

namespace App\Business\Services;

use App\Business\Billing\BusinessAccess;
use App\Business\Billing\ShopFeature;
use App\Business\Models\Account;
use App\Business\Models\Doc;
use App\Business\Models\InboxItem;
use App\Business\Models\Item;
use App\Business\Models\ItemMap;
use App\Business\Models\Link;
use App\Business\Models\Party;
use App\Business\Models\Payment;
use App\Business\Models\Setting;
use App\Business\Support\BusinessContext;
use App\Business\Support\Num;
use App\Models\User;
use App\Support\Audit;
use App\Support\BusinessInvites;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Trade connections (docs/BUSINESS_TOOLS_BUILD.md, part 12). A shop invites the business it keeps as a
 * person by a link; that business, signed in as its own shop, accepts, and each side then has its own
 * person for the other, linked. Two shops have one link at a time. An invoice posted to a linked
 * customer arrives in the customer's inbox as a bill; confirming it makes their purchase (items matched
 * once and remembered), for the same total to the laari. A payment one side records asks the other to
 * confirm it. Voiding what was sent withdraws it from the other side's inbox. Neither side reads the
 * other's books, only what was sent, the one figure "what they say" and where each sent item stands on
 * the connection page. Ending a link keeps each side's records.
 */
class ConnectionService
{
    /** Set while a confirmation writes this shop's own copy, so it is not sent back to the other side. */
    protected static bool $quiet = false;

    /** A payment already typed in counts as the same one within this many days of the other side's date. */
    public const SAME_PAYMENT_DAYS = 3;

    public function __construct(protected Books $books) {}

    /** A new invitation code for a person (any earlier unused one stops working). */
    public function invite(Party $party): string
    {
        if (Party::query()->whereKey($party->getKey())->doesntExist()) {
            throw new BooksException('That person is not one of this shop\'s.');
        }
        if (Link::query()->where('party_id', $party->getKey())->where('status', 'linked')->exists()) {
            throw new BooksException(__(':name is already linked.', ['name' => $party->name]));
        }
        $code = Str::random(32);
        $link = Link::query()->firstOrNew(['party_id' => $party->getKey(), 'status' => 'invited']);
        $link->fill(['code_hash' => hash('sha256', $code)])->save();

        return $code;
    }

    /**
     * The signed-in shop accepts an invitation: both sides are linked. Returns this shop's link. The
     * acceptor keeps the inviter as one of its own people ($partyId) or as a new one (null). A shop that
     * never had trade connections gets them switched on (they are free), and one not yet set up for
     * Business tools is set up with $kind.
     */
    public function accept(User $acceptor, string $code, ?int $partyId = null, ?string $kind = null): Link
    {
        $found = BusinessInvites::find($code) ?? throw new BooksException(__('This invitation link does not work any more. Ask for a new one.'));
        if ($found['shop_id'] === (int) $acceptor->getKey()) {
            throw new BooksException(__('That is your own invitation.'));
        }
        $inviter = User::query()->findOrFail($found['shop_id']);

        return DB::transaction(function () use ($acceptor, $inviter, $code, $partyId, $kind) {
            // One accept at a time between these two shops, so they never end up with two links
            User::query()->whereKey([$acceptor->getKey(), $inviter->getKey()])->orderBy('id')->lockForUpdate()->get(['id']);
            $this->openConnectionsFor($acceptor);

            $invitation = BusinessContext::for($inviter, function () use ($code, $acceptor) {
                $link = Link::query()->where('code_hash', hash('sha256', $code))->where('status', 'invited')->lockForUpdate()->first()
                    ?? throw new BooksException(__('This invitation link does not work any more. Ask for a new one.'));
                $already = Link::query()->where('other_shop_id', $acceptor->getKey())->where('status', 'linked')->exists();

                return ['link' => $link, 'already' => $already];
            });
            $already = $invitation['already'] || BusinessContext::for($acceptor, fn () => Link::query()->where('other_shop_id', $inviter->getKey())->where('status', 'linked')->exists());
            if ($already) {
                throw new BooksException(__('You are already linked with :shop.', ['shop' => $inviter->shopName()]));
            }

            $roles = BusinessContext::for($inviter, function () use ($invitation, $acceptor) {
                $link = $invitation['link'];
                $party = Party::query()->findOrFail($link->party_id);
                $link->forceFill(['status' => 'linked', 'other_shop_id' => $acceptor->getKey(), 'code_hash' => null, 'linked_at' => now()])->save();

                return ['supplier' => (bool) $party->is_supplier, 'customer' => (bool) $party->is_customer];
            });

            return BusinessContext::for($acceptor, function () use ($inviter, $roles, $partyId, $kind) {
                if (Setting::current() === null) {
                    if ($kind === null || ! array_key_exists($kind, (array) config('business.kinds'))) {
                        throw new BooksException(__('Choose what kind of business yours is first.'));
                    }
                    Setting::query()->create(['kind' => $kind]);
                    $this->books->ensureAccounts();
                }
                // Their customer is our supplier, and the other way round
                if ($partyId !== null) {
                    $party = Party::query()->active()->find($partyId);
                    if ($party === null || Link::query()->where('party_id', $party->getKey())->where('status', 'linked')->exists()) {
                        throw new BooksException(__('Pick one of your own people who is not linked to another business.'));
                    }
                    $party->forceFill(['is_supplier' => $party->is_supplier || $roles['customer'], 'is_customer' => $party->is_customer || $roles['supplier']])->save();
                } else {
                    $party = Party::query()->create(['name' => $inviter->shopName(), 'is_supplier' => $roles['customer'], 'is_customer' => $roles['supplier']]);
                }

                return Link::query()->create(['party_id' => $party->getKey(), 'other_shop_id' => $inviter->getKey(), 'status' => 'linked', 'linked_at' => now()]);
            });
        });
    }

    /**
     * Trade connections are free (config/business.php), to bring businesses in: a shop that never had
     * them gets them switched on by accepting an invitation, with no price. One that iruali switched off
     * or made read-only stays as it is.
     */
    protected function openConnectionsFor(User $shop): void
    {
        $state = BusinessAccess::state($shop, 'connections');
        if ($state === ShopFeature::ON) {
            return;
        }
        $row = ShopFeature::query()->where('shop_id', $shop->getKey())->where('feature', 'connections')->first();
        if ($state === ShopFeature::READ_ONLY || ! $shop->isSeller() || ($row !== null && ($row->changed_by !== null || $row->turned_off_at !== null))) {
            throw new BooksException(__('Trade connections are switched off for your shop. Ask iruali to switch them on.'));
        }
        $before = $row?->only(['state', 'billing', 'price', 'trial_until', 'note']);
        $row ??= new ShopFeature(['shop_id' => $shop->getKey(), 'feature' => 'connections']);
        $row->fill(['state' => ShopFeature::ON, 'billing' => null, 'price' => 0, 'billing_from' => now()->startOfDay(), 'asked_at' => null, 'note' => 'Switched on by accepting a trade invitation'])->save();
        Audit::record('business.feature.changed', $row, ['shop_id' => $shop->getKey(), 'shop' => $shop->shopName(), 'feature' => 'connections', 'before' => $before, 'after' => $row->only(['state', 'billing', 'price', 'trial_until', 'note'])]);
    }

    /** End a connection on both sides; each keeps its own records. */
    public function end(Link $link): void
    {
        $other = $link->other_shop_id;
        $link->forceFill(['status' => 'ended', 'ended_at' => now(), 'code_hash' => null])->save();
        if ($other !== null && ($otherLink = BusinessInvites::counterpart(BusinessContext::requireShopId(), (int) $other)) !== null && ($shop = User::query()->find($other)) !== null) {
            BusinessContext::for($shop, fn () => Link::query()->whereKey($otherLink)->update(['status' => 'ended', 'ended_at' => now()]));
        }
    }

    /** After an invoice is posted: a linked customer gets it as a bill to confirm. */
    public function sentInvoice(Doc $doc): void
    {
        if (self::$quiet || $doc->kind !== 'sale' || $doc->party_id === null) {
            return;
        }
        $link = Link::query()->where('party_id', $doc->party_id)->where('status', 'linked')->first();
        if ($link === null || $link->other_shop_id === null) {
            return;
        }
        $payload = [
            'number' => $doc->number, 'date' => $doc->date->toDateString(), 'due' => $doc->due_date?->toDateString(),
            'subtotal' => (string) $doc->subtotal, 'gst' => (string) $doc->gst, 'total' => (string) $doc->total,
            'lines' => $doc->lines()->get()->map(fn ($l) => [
                'ref' => $l->item_id ? 'item:'.$l->item_id : 'words:'.mb_substr((string) $l->description, 0, 150),
                'description' => $l->description, 'quantity' => (string) $l->quantity, 'unit' => $l->unit,
                'unit_price' => (string) $l->unit_price, 'gst' => (float) $l->gst > 0,
                'line_total' => (string) $l->line_total, 'gst_amount' => (string) $l->gst,
            ])->all(),
        ];
        $this->deliver($link, 'bill', (int) $doc->getKey(), $payload);
    }

    /** After a payment is recorded: the linked other side is asked to confirm it. */
    public function sentPayment(Payment $payment): void
    {
        if (self::$quiet || $payment->party_id === null || $payment->against !== null) {
            return;
        }
        $link = Link::query()->where('party_id', $payment->party_id)->where('status', 'linked')->first();
        if ($link === null || $link->other_shop_id === null) {
            return;
        }
        $this->deliver($link, 'payment', (int) $payment->getKey(), [
            'direction' => $payment->direction, 'amount' => (string) $payment->amount, 'date' => $payment->date->toDateString(), 'reference' => $payment->reference,
        ]);
    }

    /**
     * After this shop voids an invoice or a payment (DocService::void, PaymentService::void): what it
     * sent a linked shop can no longer be confirmed there ("withdrawn"); one already confirmed is marked
     * so that shop is told to void its own copy. That shop's books are never changed from here. It runs
     * once the void is saved, and a problem in it is reported, never failing the void.
     */
    public function withdrawn(Doc|Payment $source): void
    {
        try {
            $kind = $source instanceof Payment ? 'payment' : ($source->kind === 'sale' ? 'bill' : null);
            if ($kind === null || $source->party_id === null) {
                return;
            }
            $from = BusinessContext::requireShopId();
            $partyId = (int) $source->party_id;
            $sourceId = (int) $source->getKey();
            DB::afterCommit(fn () => rescue(fn () => $this->markWithdrawn($from, $partyId, $kind, $sourceId)));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    protected function markWithdrawn(int $from, int $partyId, string $kind, int $sourceId): void
    {
        $sender = User::query()->find($from);
        if ($sender === null) {
            return;
        }
        // Every shop this person was linked to (a link since ended still had it sent)
        $others = BusinessContext::for($sender, fn () => Link::query()->where('party_id', $partyId)->whereNotNull('other_shop_id')->whereIn('status', ['linked', 'ended'])->pluck('other_shop_id')->unique()->all());
        foreach ($others as $otherId) {
            if (($other = User::query()->find($otherId)) === null) {
                continue;
            }
            BusinessContext::for($other, fn () => DB::transaction(function () use ($from, $kind, $sourceId) {
                $item = InboxItem::query()->where('from_shop_id', $from)->where('kind', $kind)->where('source_id', $sourceId)->whereNull('withdrawn_at')->lockForUpdate()->first();
                $item?->forceFill(['status' => $item->status === 'confirmed' ? 'confirmed' : 'withdrawn', 'withdrawn_at' => now()])->save();
            }));
        }
    }

    /**
     * Confirm a bill: it becomes this shop's purchase from the linked seller, for the bill's total. $items
     * maps a line's position to one of this shop's items, or to null for words only; a line left out
     * takes the item matched last time. Each choice is remembered for the next bill.
     *
     * @param  array<int, int|null>  $items
     */
    public function confirmBill(InboxItem $inbox, array $items = [], ?User $by = null): Doc
    {
        return DB::transaction(function () use ($inbox, $items, $by) {
            $locked = $this->lockOpen($inbox, 'bill');
            $itemIds = [];
            foreach (array_values((array) ($locked->payload['lines'] ?? [])) as $i => $line) {
                $remembered = ItemMap::query()->where('from_shop_id', $locked->from_shop_id)->where('their_item', $line['ref']);
                if (array_key_exists($i, $items)) {
                    $item = $items[$i] ? (Item::query()->find($items[$i]) ?? throw new BooksException(__('That item is not one of yours.'))) : null;
                    $item !== null
                        ? ItemMap::query()->updateOrCreate(['from_shop_id' => $locked->from_shop_id, 'their_item' => $line['ref']], ['item_id' => $item->getKey()])
                        : $remembered->delete();
                } else {
                    $itemId = $remembered->value('item_id');
                    $item = $itemId ? Item::query()->find($itemId) : null;
                }
                $itemIds[$i] = $item?->getKey();
            }
            $party = $this->partyFor((int) $locked->from_shop_id);
            $doc = app(DocService::class)->purchase($party, (string) $locked->payload['date'], $this->purchaseLines($locked->payload, $itemIds), isset($locked->payload['due']) ? Carbon::parse($locked->payload['due']) : null, (string) $locked->payload['number'], null, null, $by);
            if ($doc->totalLaari() !== Num::toInt((string) ($locked->payload['total'] ?? '0'), Num::MONEY)) {
                throw new BooksException(__('The GST on this bill was worked out at another rate than today\'s, so it cannot be added as it is. Question it, or add the purchase yourself.'));
            }
            $locked->forceFill(['status' => 'confirmed', 'result_id' => $doc->getKey()])->save();

            return $doc;
        });
    }

    /**
     * The bill's lines as this shop's purchase lines, for exactly the seller's total. A GST-registered
     * shop takes them as the seller wrote them, its GST split out the same way. Any other shop cannot
     * claim GST back, so each line's GST becomes part of what it cost: its price includes it. A price is
     * whole laari, so what rounding leaves over goes on the last line, and anything that line's quantity
     * cannot take to the laari on a line of its own.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<int, int|null>  $itemIds  by line position
     * @return list<array{item_id: ?int, description: string, quantity: int, unit_price: int, gst: bool}>
     */
    protected function purchaseLines(array $payload, array $itemIds): array
    {
        $lines = [];
        foreach (array_values((array) ($payload['lines'] ?? [])) as $i => $line) {
            $lines[] = ['item_id' => $itemIds[$i] ?? null, 'description' => (string) $line['description'], 'quantity' => Num::toInt((string) $line['quantity'], Num::QUANTITY), 'unit_price' => Num::toInt((string) $line['unit_price'], Num::MONEY), 'gst' => (bool) ($line['gst'] ?? false)];
        }
        $gst = Num::toInt((string) ($payload['gst'] ?? '0'), Num::MONEY);
        if ($lines === [] || $gst === 0 || DocService::gstBasis() > 0) {
            return $lines;
        }

        // What each line came to with its GST, as the seller worked it out (a bill sent before lines
        // carried their own GST shares the total over its GST lines)
        $sent = array_values((array) $payload['lines']);
        $nets = array_map(fn (array $line, int $i) => isset($sent[$i]['line_total']) ? Num::toInt((string) $sent[$i]['line_total'], Num::MONEY) : Num::lineTotal($line['unit_price'], $line['quantity']), $lines, array_keys($lines));
        if (isset($sent[0]['gst_amount'])) {
            $gsts = array_map(fn (array $line) => Num::toInt((string) ($line['gst_amount'] ?? '0'), Num::MONEY), $sent);
        } else {
            $weights = array_map(fn (array $line, int $net) => $line['gst'] ? $net : 0, $lines, $nets);
            $gsts = array_sum($weights) > 0 ? Num::split($gst, $weights) : array_fill(0, count($lines), 0);
        }
        $targets = array_map(fn (int $net, int $lineGst) => $net + $lineGst, $nets, $gsts);
        $last = count($lines) - 1;
        $targets[$last] += Num::toInt((string) $payload['total'], Num::MONEY) - array_sum($targets);

        $left = 0;
        foreach ($lines as $i => &$line) {
            $target = $targets[$i] + ($i === $last ? $left : 0);
            // The highest price whose line total is not over the target
            $line['unit_price'] = intdiv(max(0, $target) * 1000 + 499, $line['quantity']);
            $line['gst'] = false;
            $left += $targets[$i] - Num::lineTotal($line['unit_price'], $line['quantity']);
        }
        unset($line);
        if ($left > 0) {
            $lines[] = ['item_id' => null, 'description' => __('GST rounding on :number', ['number' => (string) ($payload['number'] ?? '')]), 'quantity' => 1000, 'unit_price' => $left, 'gst' => false];
        }

        return $lines;
    }

    /**
     * Confirm a payment the other side recorded: this shop records its own side of it. When it looks as
     * if this shop typed the same payment in itself, it is refused unless $again says it really is
     * another one (or alreadyRecorded() says which one it is).
     */
    public function confirmPayment(InboxItem $inbox, Account $account, ?User $by = null, bool $again = false): Payment
    {
        return DB::transaction(function () use ($inbox, $account, $by, $again) {
            $locked = $this->lockOpen($inbox, 'payment');
            if (! $again && ($same = $this->samePayment($locked)) !== null) {
                throw new BooksException(__('You already have a payment of :amount on :date. If this is that one, say so; if it is another, tick "Record it again".', ['amount' => Money::format($same->amountLaari() / 100), 'date' => $same->date->translatedFormat('j M Y')]));
            }
            $party = $this->partyFor((int) $locked->from_shop_id);
            self::$quiet = true;
            try {
                $payment = app(PaymentService::class)->record($party, $locked->payload['direction'] === 'out' ? 'in' : 'out', Num::toInt((string) $locked->payload['amount'], Num::MONEY), (string) $locked->payload['date'], $account, 'transfer', $locked->payload['reference'] ?? null, __('Confirmed from iruali'), [], $by);
            } finally {
                self::$quiet = false;
            }
            $locked->forceFill(['status' => 'confirmed', 'result_id' => $payment->getKey()])->save();

            return $payment;
        });
    }

    /** The payment is one this shop already typed in: confirmed against that one, nothing new recorded. */
    public function alreadyRecorded(InboxItem $inbox, int $paymentId): Payment
    {
        return DB::transaction(function () use ($inbox, $paymentId) {
            $locked = $this->lockOpen($inbox, 'payment');
            $payment = $this->samePayments($locked)?->whereKey($paymentId)->first()
                ?? throw new BooksException(__('That is not a payment of the same amount with them, near that day.'));
            $locked->forceFill(['status' => 'confirmed', 'result_id' => $payment->getKey()])->save();

            return $payment;
        });
    }

    /** A payment this shop typed in itself that looks like the one in the inbox item, or null. */
    public function samePayment(InboxItem $item): ?Payment
    {
        if ($item->kind !== 'payment' || ! $item->isOpen()) {
            return null;
        }

        // The nearest in date first
        $date = Carbon::parse((string) $item->payload['date']);

        return $this->samePayments($item)?->orderBy('id')->get()->sortBy(fn (Payment $payment) => abs($payment->date->diffInDays($date)))->first();
    }

    /**
     * This shop's payments with the linked person for the same amount the same way, within
     * SAME_PAYMENT_DAYS of the other side's date, not undone and not already matched to an inbox item.
     *
     * @return \Illuminate\Database\Eloquent\Builder<Payment>|null
     */
    protected function samePayments(InboxItem $item): ?\Illuminate\Database\Eloquent\Builder
    {
        $link = Link::query()->where('other_shop_id', $item->from_shop_id)->whereIn('status', ['linked', 'ended'])->latest('id')->first();
        if ($link === null) {
            return null;
        }
        $date = Carbon::parse((string) $item->payload['date']);

        return Payment::query()->where('party_id', $link->party_id)->where('direction', ($item->payload['direction'] ?? '') === 'out' ? 'in' : 'out')
            ->where('amount', Num::toDecimal(Num::toInt((string) $item->payload['amount'], Num::MONEY), Num::MONEY))
            ->whereBetween('date', [$date->copy()->subDays(self::SAME_PAYMENT_DAYS)->toDateString(), $date->copy()->addDays(self::SAME_PAYMENT_DAYS)->toDateString()])
            ->whereNull('voided_at')->whereNull('against')
            ->whereNotIn('id', InboxItem::query()->where('kind', 'payment')->where('status', 'confirmed')->whereNotNull('result_id')->select('result_id'));
    }

    /** Question a waiting bill or payment: kept with a note, and a message thread opens with the shop that sent it. */
    public function question(InboxItem $inbox, string $note, ?User $by = null): ?\App\Models\Conversation
    {
        $note = mb_substr(trim($note), 0, 500);
        DB::transaction(function () use ($inbox, $note) {
            $locked = InboxItem::query()->whereKey($inbox->getKey())->lockForUpdate()->first();
            if ($locked === null || $locked->status !== 'waiting') {
                throw new BooksException(match ($locked?->status) {
                    'confirmed' => __('This has already been confirmed.'),
                    'questioned' => __('You have already questioned it: talk it over in the message thread.'),
                    default => __('This was cancelled: there is nothing to question.'),
                });
            }
            $locked->forceFill(['status' => 'questioned', 'note' => $note])->save();
        });
        $me = User::query()->find(BusinessContext::requireShopId());
        $from = User::query()->find($inbox->from_shop_id);
        if ($me === null || $from === null) {
            return null;
        }
        $label = $inbox->kind === 'bill' ? (string) ($inbox->payload['number'] ?? '#'.$inbox->source_id) : __('Payment of :amount', ['amount' => Money::format((float) ($inbox->payload['amount'] ?? 0))]);
        $messages = app(\App\Services\MessagingService::class);
        $conversation = $messages->tradeConversation($me, $from, $label);
        $messages->send($conversation, $by ?? $me, 'customer', $note);

        return $conversation;
    }

    /**
     * Both balances for a link, in laari from this shop's side (above zero: they owe this shop):
     * by this shop's records, by theirs (null while they keep none), and the difference.
     *
     * @return array{mine: int, theirs: ?int, difference: ?int}
     */
    public function balances(Link $link): array
    {
        $mine = $this->books->partyBalance(Party::query()->findOrFail($link->party_id));
        $theirs = null;
        if ($link->status === 'linked' && $link->other_shop_id !== null && ($otherLink = BusinessInvites::counterpart(BusinessContext::requireShopId(), (int) $link->other_shop_id)) !== null && ($shop = User::query()->find($link->other_shop_id)) !== null) {
            // The one figure read from the other side: what they say about us, turned to our side
            $theirs = BusinessContext::for($shop, function () use ($otherLink) {
                $theirLink = Link::query()->find($otherLink);
                $party = $theirLink ? Party::query()->find($theirLink->party_id) : null;

                return $party ? -app(Books::class)->partyBalance($party) : null;
            });
        }

        return ['mine' => $mine, 'theirs' => $theirs, 'difference' => $theirs === null ? null : $mine - $theirs];
    }

    /**
     * What makes up the difference between the two balances: the bills and payments only one side has
     * in its books so far (waiting or questioned, in either inbox, or confirmed and then voided by the
     * side that sent it), each with what it adds to the difference. "rest" is what they do not explain
     * (something typed in by one side only).
     *
     * @param  array{mine: int, theirs: ?int, difference: ?int}  $balances
     * @return array{rows: list<array{label: string, status: string, amount: int}>, rest: ?int}
     */
    public function differences(Link $link, array $balances): array
    {
        if ($balances['difference'] === null || $link->other_shop_id === null || ($shop = User::query()->find($link->other_shop_id)) === null) {
            return ['rows' => [], 'rest' => null];
        }
        $me = BusinessContext::requireShopId();
        // Confirmed then cancelled by the sender: still a difference only while what it became stands here
        $keep = fn (InboxItem $item) => $item->status !== 'confirmed' || $this->resultStands($item);
        $onlyOneSide = fn ($query) => $query->where(fn ($q) => $q->whereIn('status', InboxItem::OPEN)->orWhere(fn ($q) => $q->where('status', 'confirmed')->whereNotNull('withdrawn_at')))->orderBy('id')->limit(200);
        $rows = [];
        foreach (InboxItem::query()->where('from_shop_id', $shop->getKey())->tap($onlyOneSide)->get()->filter($keep) as $item) {
            $rows[] = $this->differenceRow($item, false);
        }
        // Where what this shop sent stands on their side (about this shop's own documents only)
        foreach (BusinessContext::for($shop, fn () => InboxItem::query()->where('from_shop_id', $me)->tap($onlyOneSide)->get()->filter($keep)) as $item) {
            $rows[] = $this->differenceRow($item, true);
        }

        return ['rows' => $rows, 'rest' => $balances['difference'] - array_sum(array_column($rows, 'amount'))];
    }

    /**
     * Whether what a confirmed inbox item became (a purchase, or a payment) still stands in the shop
     * whose inbox it is: once that shop has voided it, as the inbox asked, nothing is left to do.
     */
    public function resultStands(InboxItem $item): bool
    {
        return $item->result_id !== null && ($item->kind === 'bill'
            ? Doc::query()->whereKey($item->result_id)->where('status', 'posted')->exists()
            : Payment::query()->whereKey($item->result_id)->whereNull('voided_at')->exists());
    }

    /** @return array{label: string, status: string, amount: int} */
    protected function differenceRow(InboxItem $item, bool $sentByMe): array
    {
        $amount = $item->differenceLaari();
        $cancelled = $item->status === 'confirmed';
        $iPaid = $item->kind === 'payment' && (($item->payload['direction'] ?? '') === 'out') === $sentByMe;
        $money = Money::format(abs($amount) / 100);
        $label = match (true) {
            $item->kind === 'bill' => $sentByMe ? __('Your invoice :number', ['number' => $item->payload['number'] ?? '']) : __('Their bill :number', ['number' => $item->payload['number'] ?? '']),
            $iPaid => __('Your payment of :amount', ['amount' => $money]),
            default => __('Their payment of :amount', ['amount' => $money]),
        };
        $status = match (true) {
            $cancelled => $sentByMe ? __('You cancelled it after they confirmed it') : __('They cancelled it after you confirmed it'),
            $item->status === 'questioned' => $sentByMe ? __('They questioned it') : __('You questioned it'),
            default => $sentByMe ? __('Waiting for them to confirm') : __('In your inbox'),
        };

        return ['label' => $label, 'status' => $status, 'amount' => $cancelled ? -$amount : $amount];
    }

    /**
     * The inbox item locked, still open to confirm: not confirmed or withdrawn, and what was sent is
     * still posted on the other side (checked here too, in case the withdrawal has not reached it).
     */
    protected function lockOpen(InboxItem $inbox, string $kind): InboxItem
    {
        $locked = InboxItem::query()->whereKey($inbox->getKey())->where('kind', $kind)->lockForUpdate()->first();
        if ($locked === null || $locked->status === 'confirmed') {
            throw new BooksException(__('This has already been confirmed.'));
        }
        if (! $locked->isOpen() || ! $this->stillPosted($locked)) {
            throw new BooksException(__(':shop cancelled this: it cannot be confirmed.', ['shop' => User::query()->find($locked->from_shop_id)?->shopName() ?? __('The other shop')]));
        }

        return $locked;
    }

    /** Whether the document or payment the other shop sent is still posted there. */
    protected function stillPosted(InboxItem $item): bool
    {
        $sender = User::query()->find($item->from_shop_id);

        return $sender !== null && BusinessContext::for($sender, fn () => $item->kind === 'bill'
            ? Doc::query()->whereKey($item->source_id)->where('kind', 'sale')->where('status', 'posted')->sharedLock()->first(['id']) !== null
            : Payment::query()->whereKey($item->source_id)->whereNull('voided_at')->sharedLock()->first(['id']) !== null);
    }

    /** This shop's person for a linked shop. */
    protected function partyFor(int $otherShopId): Party
    {
        $link = Link::query()->where('other_shop_id', $otherShopId)->whereIn('status', ['linked', 'ended'])->latest('id')->firstOrFail();

        return Party::query()->findOrFail($link->party_id);
    }

    /** @param array<string, mixed> $payload */
    protected function deliver(Link $link, string $kind, int $sourceId, array $payload): void
    {
        $from = BusinessContext::requireShopId();
        $other = User::query()->find($link->other_shop_id);
        if ($other === null || BusinessInvites::counterpart($from, (int) $other->getKey()) === null) {
            return;
        }
        DB::afterCommit(fn () => BusinessContext::for($other, fn () => InboxItem::query()->firstOrCreate(
            ['from_shop_id' => $from, 'kind' => $kind, 'source_id' => $sourceId],
            ['payload' => $payload, 'status' => 'waiting'],
        )));
    }
}
