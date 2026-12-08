<?php

namespace App\Business\Services;

use App\Business\Billing\BusinessAccess;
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
use App\Support\BusinessInvites;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Trade connections (docs/BUSINESS_TOOLS_BUILD.md, part 12). A shop invites the business it keeps as a
 * person by a link; that business, signed in as its own shop, accepts, and each side then has its own
 * person for the other, linked. An invoice posted to a linked customer arrives in the customer's inbox
 * as a bill; confirming it makes their purchase (items matched once and remembered). A payment one side
 * records asks the other to confirm it. Neither side reads the other's books, only what was sent, and
 * the one figure "what they say" on the connection page. Ending a link keeps each side's records.
 */
class ConnectionService
{
    /** Set while a confirmation writes this shop's own copy, so it is not sent back to the other side. */
    protected static bool $quiet = false;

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

    /** The signed-in shop accepts an invitation: both sides are linked. Returns this shop's link. */
    public function accept(User $acceptor, string $code): Link
    {
        $found = BusinessInvites::find($code) ?? throw new BooksException(__('This invitation link does not work any more. Ask for a new one.'));
        if ($found['shop_id'] === (int) $acceptor->getKey()) {
            throw new BooksException(__('That is your own invitation.'));
        }
        $inviter = User::query()->findOrFail($found['shop_id']);
        if (! BusinessAccess::readable($acceptor, 'connections') || BusinessContext::for($acceptor, fn () => Setting::current()) === null) {
            throw new BooksException(__('Switch on Business tools (trade connections) for your shop first.'));
        }

        return DB::transaction(function () use ($acceptor, $inviter, $found) {
            $roles = BusinessContext::for($inviter, function () use ($found, $acceptor) {
                $link = Link::query()->whereKey($found['link_id'])->lockForUpdate()->firstOrFail();
                $party = Party::query()->findOrFail($link->party_id);
                $link->forceFill(['status' => 'linked', 'other_shop_id' => $acceptor->getKey(), 'code_hash' => null, 'linked_at' => now()])->save();

                return ['supplier' => (bool) $party->is_supplier, 'customer' => (bool) $party->is_customer];
            });

            return BusinessContext::for($acceptor, function () use ($inviter, $roles) {
                // Their customer is our supplier, and the other way round
                $party = Party::query()->firstOrCreate(['name' => $inviter->shopName()], ['is_supplier' => $roles['customer'], 'is_customer' => $roles['supplier']]);

                return Link::query()->create(['party_id' => $party->getKey(), 'other_shop_id' => $inviter->getKey(), 'status' => 'linked', 'linked_at' => now()]);
            });
        });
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
     * Confirm a bill: it becomes this shop's purchase from the linked seller. $items maps each line's
     * position to one of this shop's items (or null for words only); a match is remembered.
     *
     * @param  array<int, int|null>  $items
     */
    public function confirmBill(InboxItem $inbox, array $items = [], ?User $by = null): Doc
    {
        return DB::transaction(function () use ($inbox, $items, $by) {
            $locked = InboxItem::query()->whereKey($inbox->getKey())->where('kind', 'bill')->lockForUpdate()->first();
            if ($locked === null || $locked->status === 'confirmed') {
                throw new BooksException(__('This has already been confirmed.'));
            }
            $party = $this->partyFor((int) $locked->from_shop_id);
            $lines = [];
            foreach ((array) ($locked->payload['lines'] ?? []) as $i => $line) {
                $itemId = $items[$i] ?? ItemMap::query()->where('from_shop_id', $locked->from_shop_id)->where('their_item', $line['ref'])->value('item_id');
                $item = $itemId ? Item::query()->find($itemId) : null;
                if ($item !== null && isset($items[$i])) {
                    ItemMap::query()->updateOrCreate(['from_shop_id' => $locked->from_shop_id, 'their_item' => $line['ref']], ['item_id' => $item->getKey()]);
                }
                $lines[] = ['item_id' => $item?->getKey(), 'description' => (string) $line['description'], 'quantity' => Num::toInt((string) $line['quantity'], Num::QUANTITY), 'unit_price' => Num::toInt((string) $line['unit_price'], Num::MONEY), 'gst' => (bool) ($line['gst'] ?? false)];
            }
            $doc = app(DocService::class)->purchase($party, (string) $locked->payload['date'], $lines, isset($locked->payload['due']) ? \Illuminate\Support\Carbon::parse($locked->payload['due']) : null, (string) $locked->payload['number'], null, null, $by);
            $locked->forceFill(['status' => 'confirmed', 'result_id' => $doc->getKey()])->save();

            return $doc;
        });
    }

    /** Confirm a payment the other side recorded: this shop records its own side of it. */
    public function confirmPayment(InboxItem $inbox, Account $account, ?User $by = null): Payment
    {
        return DB::transaction(function () use ($inbox, $account, $by) {
            $locked = InboxItem::query()->whereKey($inbox->getKey())->where('kind', 'payment')->lockForUpdate()->first();
            if ($locked === null || $locked->status === 'confirmed') {
                throw new BooksException(__('This has already been confirmed.'));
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

    /** Question a bill or payment: kept with a note, and a message thread opens with the shop that sent it. */
    public function question(InboxItem $inbox, string $note, ?User $by = null): ?\App\Models\Conversation
    {
        $inbox->forceFill(['status' => 'questioned', 'note' => mb_substr(trim($note), 0, 500)])->save();
        $me = User::query()->find(BusinessContext::requireShopId());
        $from = User::query()->find($inbox->from_shop_id);
        if ($me === null || $from === null) {
            return null;
        }
        $label = $inbox->kind === 'bill' ? (string) ($inbox->payload['number'] ?? '#'.$inbox->source_id) : __('Payment of :amount', ['amount' => \App\Support\Money::format((float) ($inbox->payload['amount'] ?? 0))]);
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
