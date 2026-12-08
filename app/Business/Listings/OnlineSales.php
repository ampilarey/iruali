<?php

namespace App\Business\Listings;

use App\Business\Models\Doc;
use App\Business\Models\Entry;
use App\Business\Models\EntryLine;
use App\Business\Models\Party;
use App\Business\Models\StockMove;
use App\Business\Services\Books;
use App\Business\Services\PaymentService;
use App\Business\Support\Num;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\SellerOrder;
use App\Models\SellerPayout;
use App\Services\GstService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A shop's online sales of linked listings in its books (docs/BUSINESS_TOOLS_BUILD.md, part 10), for
 * the shop BusinessContext has set.
 *
 * The stock leaves the item when the order is placed (FollowListingStock: issued at its average cost,
 * as cost of goods sold). Once the order is paid, each shop part with linked lines that went out is a
 * sale under Selling that cannot be edited: the person is "iruali (online sales)", the lines are what
 * is still sold (out less what came back) at what the customer paid after the shop's own discounts,
 * GST on sales for a registered shop worked out as the marketplace's invoice does, iruali's share of
 * the part's commission as an expense (its GST to GST on purchases when both are registered), and
 * the rest owed by iruali until the payout clears it.
 *
 * Posted means fixed: when a cancel, a return or a pre-order's stock changes what is sold, the sale is
 * voided on that day and made again for what is left. The marketplace's own GST report puts a refund
 * in the month it happens, and so does this.
 */
class OnlineSales
{
    /** biz_docs.source_type of an online sale: source_id is the shop's part of the order (seller_orders) */
    public const SOURCE = 'seller_order';

    public function __construct(protected Books $books, protected PaymentService $payments) {}

    /** The person online sales are owed by, found by its key whatever it is called now; made on first use. */
    public function party(): Party
    {
        $party = $this->existingParty();
        if ($party !== null) {
            return $party;
        }
        try {
            return DB::transaction(function () {
                $party = new Party(['name' => 'iruali (online sales)', 'is_customer' => true]);
                $party->forceFill(['system_key' => Party::ONLINE_SALES])->save();

                return $party;
            });
        } catch (QueryException $e) {
            // Made at the same moment by another job (the key is unique per shop)
            return $this->existingParty() ?? throw $e;
        }
    }

    public function existingParty(): ?Party
    {
        return Party::query()->where('system_key', Party::ONLINE_SALES)->first();
    }

    /**
     * Bring a part's online sale in line with its order and stock moves: booked once the order is paid,
     * voided and made again when what is sold changes, voided when nothing is sold any more. Safe to
     * call any number of times, and from jobs running at the same moment (one at a time per shop).
     */
    public function sync(SellerOrder $part): void
    {
        $order = Order::withTrashed()->find($part->order_id);
        if ($order === null) {
            return;
        }
        $current = Doc::query()->where('source_type', self::SOURCE)->where('source_id', $part->getKey())->where('status', 'posted')->exists();
        if (! $current && $order->payment_status !== 'paid') {
            return;
        }
        $party = $this->party();
        DB::transaction(function () use ($part, $order, $party) {
            Party::query()->whereKey($party->getKey())->lockForUpdate()->first(); // one change to online sales at a time
            $current = Doc::query()->where('source_type', self::SOURCE)->where('source_id', $part->getKey())->where('status', 'posted')->lockForUpdate()->first();
            $wanted = $order->payment_status === 'paid' ? $this->wanted($part->fresh() ?? $part, $order) : null;
            if ($this->rowsOf($current) === self::figures($wanted['rows'] ?? null)) {
                return; // nothing changed
            }
            if ($current !== null) {
                $this->void($current, $wanted === null ? __('Nothing of it is sold any more.') : __('What is sold changed.'));
            }
            if ($wanted !== null) {
                $this->post($part, $order, $party, $wanted);
            }
            $this->payments->applyCredit($party, 'in');
        });

        // A part already paid out: the payout clears what it is owed now
        $payout = $part->payout_id ? SellerPayout::query()->find($part->payout_id) : null;
        if ($payout !== null && $payout->status === 'paid') {
            $this->clear($payout);
        }
    }

    /**
     * A payout was paid: what iruali still owes on the online sales of its parts is received into the
     * bank, whatever has happened to the listings and to the stock feature since. Once: a repeat finds
     * nothing left open.
     */
    public function clear(SellerPayout $payout): void
    {
        $party = $this->existingParty();
        if ($party === null || $payout->status !== 'paid') {
            return;
        }
        $parts = SellerOrder::query()->where('payout_id', $payout->getKey())->where('seller_id', $payout->seller_id)->pluck('id');
        if ($parts->isEmpty()) {
            return;
        }
        DB::transaction(function () use ($payout, $party, $parts) {
            Party::query()->whereKey($party->getKey())->lockForUpdate()->first();
            $docs = Doc::query()->where('source_type', self::SOURCE)->whereIn('source_id', $parts)->where('status', 'posted')->orderBy('id')->get();
            $open = (int) $docs->sum(fn (Doc $doc) => $doc->openLaari());
            if ($open <= 0) {
                return;
            }
            $day = $payout->paid_at ?? now();
            if ($this->books->isClosed($day)) {
                $day = now();
            }
            $this->payments->record($party, 'in', $open, $day, $this->books->account('bank'), 'transfer', 'Payout #'.$payout->getKey(), __('iruali payout'),
                $docs->map(fn (Doc $doc) => (int) $doc->getKey())->values()->all());
        });
    }

    /**
     * The moves of an order line in item units and laari: what went out, what came back, and the item.
     *
     * @return array{out: int, back: int, out_value: int, back_value: int, item_id: ?int}
     */
    public static function lineMoves(int $lineId): array
    {
        $moves = StockMove::query()->where('source_type', 'order_item')->where('source_id', $lineId)->orderBy('id')->get();
        $outs = $moves->filter(fn (StockMove $m) => Num::toInt((string) $m->quantity, Num::QUANTITY) < 0);
        $backs = $moves->filter(fn (StockMove $m) => Num::toInt((string) $m->quantity, Num::QUANTITY) > 0);
        $sum = fn (Collection $rows, string $column, int $scale) => abs((int) $rows->sum(fn (StockMove $m) => Num::toInt((string) $m->getAttribute($column), $scale)));

        return [
            'out' => $sum($outs, 'quantity', Num::QUANTITY),
            'back' => $sum($backs, 'quantity', Num::QUANTITY),
            'out_value' => $sum($outs, 'value', Num::MONEY),
            'back_value' => $sum($backs, 'value', Num::MONEY),
            'item_id' => $outs->first()?->item_id !== null ? (int) $outs->first()->item_id : null,
        ];
    }

    /** Listing units the marketplace took from stock for a line: all of them, or a pre-order's units whose stock arrived. */
    public static function taken(OrderItem $line): int
    {
        return $line->is_preorder ? min((int) $line->quantity, (int) $line->preorder_allocated_quantity) : (int) $line->quantity;
    }

    /**
     * What the part's online sale should be now, or null when nothing of it is sold (or it was free).
     *
     * @return array{rows: list<array<string, mixed>>, subtotal: int, gst: int, commission: int, commission_gst: int, total: int}|null
     */
    protected function wanted(SellerOrder $part, Order $order): ?array
    {
        $lines = OrderItem::query()->where('order_id', $order->getKey())->with(['product' => fn ($q) => $q->withTrashed()])->orderBy('id')->get()
            ->filter(fn (OrderItem $line) => $line->product !== null && (int) $line->product->seller_id === (int) $part->seller_id);
        $registered = (bool) $part->gst_registered;
        $rate = (float) $part->gst_rate;
        $rows = [];
        $gross = $subtotal = $gst = 0;
        foreach ($lines as $line) {
            $moves = self::lineMoves((int) $line->getKey());
            $sold = $moves['out'] - $moves['back'];
            $taken = self::taken($line);
            if ($moves['out'] <= 0 || $sold <= 0 || $taken <= 0 || (int) $line->quantity <= 0) {
                continue; // nothing went out (not linked then, or refused), or all of it came back
            }
            $units = min($taken, Num::divideRounded($taken * $sold, $moves['out']));
            if ($units <= 0) {
                continue;
            }
            // What the customer paid for these units after the shop's own discounts (what the shop earns on)
            $lineNet = Num::toInt((string) $line->price, Num::MONEY) * (int) $line->quantity - Num::toInt((string) $line->shopDiscount(), Num::MONEY);
            $paid = max(0, Num::divideRounded($lineNet * $units, (int) $line->quantity));
            // Prices include GST: a registered shop's part is split as its marketplace invoice is (GstService::gstIncluded)
            $lineGst = $registered ? (int) round(GstService::gstIncluded($paid / 100, $rate) * 100) : 0;
            $before = $paid - $lineGst;
            $rows[] = [
                'description' => mb_substr($line->displayName(), 0, 200),
                'quantity' => Num::toDecimal($units * 1000, Num::QUANTITY),
                'unit_price' => Num::toDecimal(Num::divideRounded($before, $units), Num::MONEY),
                'gst_rate' => Num::toDecimal($lineGst > 0 ? (int) round($rate * 100) : 0, Num::MONEY),
                'line_total' => Num::toDecimal($before, Num::MONEY),
                'gst' => Num::toDecimal($lineGst, Num::MONEY),
                'cost' => Num::toDecimal($moves['out_value'] - $moves['back_value'], Num::MONEY),
            ];
            $gross += $paid;
            $subtotal += $before;
            $gst += $lineGst;
        }
        if ($rows === [] || $gross <= 0) {
            return null;
        }

        // iruali's commission on these goods: their share of the part's (worked out on the goods after the shop's discounts)
        $partNet = Num::toInt((string) $part->subtotal, Num::MONEY) - Num::toInt((string) ($part->shop_discount ?? '0'), Num::MONEY);
        $commission = $partNet > 0 ? min($gross, Num::divideRounded(Num::toInt((string) $part->commission_amount, Num::MONEY) * $gross, $partNet)) : 0;
        // Its GST is claimable when iruali was registered for the order and so is the shop (the commission invoice's tax lines)
        $commissionGst = $commission > 0 && $partNet > 0 && $registered && (bool) $order->gst_platform_registered
            ? min($commission, Num::divideRounded(Num::toInt((string) ($part->commission_gst ?? '0'), Num::MONEY) * $gross, $partNet)) : 0;
        if ($commission > 0) {
            $rows[] = [
                'description' => $commissionGst > 0 ? __('iruali commission (GST :gst in it)', ['gst' => Num::toDecimal($commissionGst, Num::MONEY)]) : __('iruali commission'),
                'quantity' => Num::toDecimal(1000, Num::QUANTITY),
                'unit_price' => Num::toDecimal(-$commission, Num::MONEY),
                'gst_rate' => Num::toDecimal(0, Num::MONEY),
                'line_total' => Num::toDecimal(-$commission, Num::MONEY),
                'gst' => Num::toDecimal(0, Num::MONEY),
                'cost' => null,
            ];
        }

        return ['rows' => $rows, 'subtotal' => $subtotal, 'gst' => $gst, 'commission' => $commission, 'commission_gst' => $commissionGst, 'total' => $gross - $commission];
    }

    /**
     * Lines without their words (written in the language of whoever set the job off), to compare figures.
     *
     * @param  list<array<string, mixed>>|null  $rows
     * @return list<array<string, mixed>>|null
     */
    protected static function figures(?array $rows): ?array
    {
        return $rows === null ? null : array_map(fn (array $row) => array_diff_key($row, ['description' => true]), $rows);
    }

    /**
     * A document's lines as figures() gives wanted() ones, to tell whether anything changed.
     *
     * @return list<array<string, mixed>>|null
     */
    protected function rowsOf(?Doc $doc): ?array
    {
        return $doc?->lines()->get()->map(fn ($line) => [
            'quantity' => (string) $line->quantity,
            'unit_price' => (string) $line->unit_price,
            'gst_rate' => (string) $line->gst_rate,
            'line_total' => (string) $line->line_total,
            'gst' => (string) $line->gst,
            'cost' => $line->cost !== null ? (string) $line->cost : null,
        ])->values()->all();
    }

    /**
     * @param  array{rows: list<array<string, mixed>>, subtotal: int, gst: int, commission: int, commission_gst: int, total: int}  $wanted
     */
    protected function post(SellerOrder $part, Order $order, Party $party, array $wanted): void
    {
        $label = __('Online order :number', ['number' => $order->order_number]);
        // The part's invoice number (or the order's), with -2, -3... when it is made again
        $earlier = Doc::query()->where('source_type', self::SOURCE)->where('source_id', $part->getKey())->count();
        $number = (string) ($part->invoice_number ?: $order->order_number);
        $doc = new Doc(['kind' => 'sale', 'party_id' => $party->getKey(), 'date' => today()->toDateString(), 'note' => $label, 'source_type' => self::SOURCE, 'source_id' => $part->getKey()]);
        $doc->forceFill([
            'number' => mb_substr($earlier > 0 ? $number.'-'.($earlier + 1) : $number, 0, 40),
            'status' => 'posted',
            'subtotal' => Num::toDecimal($wanted['subtotal'], Num::MONEY),
            'gst' => Num::toDecimal($wanted['gst'], Num::MONEY),
            'total' => Num::toDecimal($wanted['total'], Num::MONEY),
            'paid' => '0.00',
            'due_date' => null,
        ])->save();
        foreach ($wanted['rows'] as $i => $row) {
            $doc->lines()->create($row + ['sort' => $i]);
        }

        $lines = [];
        if ($wanted['total'] > 0) {
            $lines[] = ['account' => 'receivable', 'party' => $party, 'debit' => $wanted['total']];
        }
        if ($wanted['commission'] - $wanted['commission_gst'] > 0) {
            $lines[] = ['account' => 'expense.iruali', 'debit' => $wanted['commission'] - $wanted['commission_gst']];
        }
        if ($wanted['commission_gst'] > 0) {
            $lines[] = ['account' => 'gst_purchases', 'debit' => $wanted['commission_gst']];
        }
        if ($wanted['subtotal'] > 0) {
            $lines[] = ['account' => 'sales', 'credit' => $wanted['subtotal']];
        }
        if ($wanted['gst'] > 0) {
            $lines[] = ['account' => 'gst_sales', 'credit' => $wanted['gst']];
        }
        $entry = $this->books->post(today(), $label, $lines, 'doc', (int) $doc->getKey());
        $doc->forceFill(['entry_id' => $entry->getKey()])->save();
    }

    /**
     * Void an online sale on today's date (a refund belongs to the day it happens): the opposite entry,
     * and what had been paid on it goes back to the person as credit for the sale made again.
     */
    protected function void(Doc $doc, string $reason): void
    {
        $entry = $doc->entry_id !== null ? Entry::query()->find($doc->entry_id) : null;
        if ($entry !== null) {
            $lines = $entry->lines()->with(['account', 'party'])->get()->map(fn (EntryLine $line) => [
                'account' => $line->account,
                'party' => $line->party,
                'debit' => Num::toInt((string) $line->credit, Num::MONEY),
                'credit' => Num::toInt((string) $line->debit, Num::MONEY),
            ])->all();
            $this->books->post(today(), __('Voided :number: :reason', ['number' => $doc->number, 'reason' => $reason]), $lines, 'doc', (int) $doc->getKey());
        }
        $doc->payments()->delete();
        $doc->forceFill(['status' => 'void', 'paid' => '0.00', 'voided_at' => now(), 'void_reason' => mb_substr($reason, 0, 200)])->save();
    }
}
