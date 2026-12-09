<?php

namespace App\Business\Listings;

use App\Business\Billing\ShopFeatureCharge;
use App\Business\Models\Doc;
use App\Business\Models\Entry;
use App\Business\Models\EntryLine;
use App\Business\Models\Party;
use App\Business\Models\Payment;
use App\Business\Models\PaymentDoc;
use App\Business\Models\Setting;
use App\Business\Models\StockMove;
use App\Business\Services\Books;
use App\Business\Services\DocService;
use App\Business\Services\PaymentService;
use App\Business\Support\Num;
use App\Models\Dispute;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ReturnRequest;
use App\Models\SellerAdjustment;
use App\Models\SellerOrder;
use App\Models\SellerPayout;
use App\Services\GstService;
use App\Support\RefundSplit;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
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
 *
 * The marketplace goes on while the books are closed: what it does is booked on the first day after the
 * books are closed through (bookingDay()), never refused, so the item always follows what was sold.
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
     * The day the marketplace's work is booked on: the day itself (today when none is given), or the
     * first day after the books are closed through when that day is closed. An order, a cancel or a
     * payout always reaches the books and the item; a closed day keeps the figures it was closed with.
     */
    public function bookingDay(CarbonInterface|string|null $day = null): Carbon
    {
        $day = Carbon::parse($day ?? today())->startOfDay();
        $closed = Setting::current()?->closed_through;

        return $closed !== null && $day->lte($closed) ? Carbon::parse($closed)->addDay()->startOfDay() : $day;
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
     * A payout was paid: the books record what it really paid, whatever has happened to the listings and
     * to the stock feature since. The payout (PayoutService::allocate) is the shop's earnings on its parts
     * plus the adjustments settled in it, so:
     *
     *  - what it paid toward the books is the earnings on the parts' lines booked as online sales, as if
     *    nothing had come back (the returns are among its adjustments), plus the share of its other
     *    adjustments that is on those lines (bookedShare(): returns, disputes, a kept booking fee) and
     *    iruali's fees taken from it; the earnings on lines never booked (not linked, the shop's own
     *    delivery charge) and what the shop gave back for them stay out;
     *  - when iruali owes more on these sales than that, the rest is what it took back (a refund the stock
     *    did not follow): it comes off the sales;
     *  - each of iruali's fees (Business tools, the listing helper) is an iruali fee, its GST claimed when
     *    both are registered, set off against what iruali owes (paid from the bank when nothing is owed);
     *  - the rest reached the bank.
     *
     * "Owed by iruali" then clears and the bank moves by what the payout paid. Once: a repeat (a part's sale
     * made again since, e.g. a pre-order's stock arrived) receives only what is open on its sales now.
     */
    public function clear(SellerPayout $payout): void
    {
        $party = $this->existingParty();
        if ($party === null || $payout->status !== 'paid') {
            return;
        }
        $parts = SellerOrder::query()->where('payout_id', $payout->getKey())->where('seller_id', $payout->seller_id)->orderBy('id')->get();
        if ($parts->isEmpty()) {
            return;
        }
        DB::transaction(function () use ($payout, $party, $parts) {
            Party::query()->whereKey($party->getKey())->lockForUpdate()->first();
            $reference = 'Payout #'.$payout->getKey();
            $docs = Doc::query()->where('source_type', self::SOURCE)->whereIn('source_id', $parts->modelKeys())->where('status', 'posted')->orderBy('id')->get();
            $docIds = $docs->map(fn (Doc $doc) => (int) $doc->getKey())->values()->all();
            $open = (int) $docs->sum(fn (Doc $doc) => $doc->openLaari());
            $day = $this->bookingDay($payout->paid_at ?? now());
            $bank = $this->books->account('bank');

            $cleared = Payment::query()->where('party_id', $party->getKey())->where('reference', $reference)->exists()
                || Entry::query()->where('source_type', 'seller_payout')->where('source_id', $payout->getKey())->exists();
            if ($cleared) {
                if ($open > 0) {
                    $this->payments->record($party, 'in', $open, $day, $bank, 'transfer', $reference, __('iruali payout'), $docIds);
                }

                return;
            }

            $adjustments = SellerAdjustment::query()->where('payout_id', $payout->getKey())->where('seller_id', $payout->seller_id)->orderBy('id')->get();
            $fees = $adjustments->filter(fn (SellerAdjustment $a) => ($a->shop_feature_charge_id !== null || $a->ai_listing_id !== null) && self::laari($a->amount) < 0);
            $paid = (int) $parts->sum(fn (SellerOrder $part) => $this->bookedEarnings($part))
                + (int) $adjustments->diffKeys($fees)->sum(fn (SellerAdjustment $a) => $this->bookedShare($a));

            // iruali owes more on these sales than the payout paid toward them: it took that back, from what it
            // owed, and beyond that from money the books do not hold (earnings never booked)
            $owed = $open - $this->credit($party);
            if ($owed > $paid) {
                $note = __('Refunds and other deductions iruali took from payout #:id', ['id' => $payout->getKey()]);
                $setOff = min($owed - $paid, max(0, $owed));
                if ($setOff > 0) {
                    $this->setOff($party, $setOff, $day, 'sales', [['account' => 'sales', 'debit' => $setOff]], $reference, $note);
                }
                if ($owed - $paid > $setOff) {
                    $this->books->post($day, $note, [['account' => 'sales', 'debit' => $owed - $paid - $setOff], ['account' => $bank, 'credit' => $owed - $paid - $setOff]], 'seller_payout', (int) $payout->getKey());
                }
            }

            $left = $paid;
            foreach ($fees as $fee) {
                $amount = -self::laari($fee->amount);
                $gst = $this->feeGst($fee, $amount);
                $lines = [['account' => 'expense.iruali', 'debit' => $amount - $gst]];
                if ($gst > 0) {
                    $lines[] = ['account' => 'gst_purchases', 'debit' => $gst];
                }
                $note = __(':fee, taken from payout #:id', ['fee' => (string) $fee->reason, 'id' => $payout->getKey()]);
                if ($amount <= $left) {
                    $this->setOff($party, $amount, $day, 'expense.iruali', $lines, $reference, $note);
                    $left -= $amount;
                } else {
                    // Nothing (or too little) owed on the books for it: taken from money the books do not hold
                    $this->books->post($day, $note, array_merge($lines, [['account' => $bank, 'credit' => $amount]]), 'seller_payout', (int) $payout->getKey());
                }
            }

            if ($left > 0) {
                $this->payments->record($party, 'in', $left, $day, $bank, 'transfer', $reference, __('iruali payout'), $docIds);
            }
            $this->payments->applyCredit($party, 'in', $docIds);
        });
    }

    /**
     * What the payout paid for a part's lines booked as online sales: what its sale would be had nothing
     * come back (0 when it was never booked).
     */
    protected function bookedEarnings(SellerOrder $part): int
    {
        $order = Order::withTrashed()->find($part->order_id);
        if ($order === null || Doc::query()->where('source_type', self::SOURCE)->where('source_id', $part->getKey())->doesntExist()) {
            return 0;
        }

        return $this->wanted($part, $order, true)['total'] ?? 0;
    }

    /**
     * The part of an adjustment that is on lines booked as online sales, in laari (0 when none of it is):
     *
     *  - a return: what the shop gave back for its lines that went out of an item, their share of the
     *    returned lines' value after the shop's discounts (RefundSplit shares a refund by that value);
     *  - a dispute (and its deduction given back on a cancel): what the shop gave back for the part's
     *    goods, in the share of them its online sale holds;
     *  - a kept booking fee: all of it.
     *
     * The shop's own delivery charge refunded (RefundSplit's shop_delivery) is never booked, like the
     * charge itself; nor is anything entered by hand or on a part never booked.
     */
    protected function bookedShare(SellerAdjustment $adjustment): int
    {
        $amount = self::laari($adjustment->amount);
        $dispute = $adjustment->dispute_id !== null ? Dispute::query()->find($adjustment->dispute_id) : null;
        $return = $dispute === null && $adjustment->return_request_id !== null ? ReturnRequest::query()->find($adjustment->return_request_id) : null;
        $partId = $adjustment->seller_order_id ?? $dispute->seller_order_id ?? $return->seller_order_id;
        $part = $partId !== null ? SellerOrder::query()->find($partId) : null;
        $order = $part !== null ? Order::withTrashed()->find($part->order_id) : null;
        if ($part === null || $order === null || Doc::query()->where('source_type', self::SOURCE)->where('source_id', $part->getKey())->doesntExist()) {
            return 0; // entered by hand, or on a part never booked
        }
        if ($dispute === null && $return === null) {
            return $amount; // a kept booking fee
        }

        if ($return !== null) {
            // The returned lines' value after the shop's discounts, and that of the ones that went out of an item
            $booked = $all = 0;
            foreach ($return->items()->with('orderItem')->get() as $row) {
                $line = $row->orderItem;
                if ($line === null) {
                    continue;
                }
                $net = Num::divideRounded(self::lineNet($line) * (int) $row->quantity, max(1, (int) $line->quantity));
                $all += $net;
                $booked += self::lineMoves((int) $line->getKey())['out'] > 0 ? $net : 0;
            }
            $split = RefundSplit::of($part, (float) $return->refund_amount, (float) $return->items_value, $return->itemsNetValue(), RefundSplit::before($part, 'return', (int) $return->getKey()));
        } else {
            // The part's goods after the shop's discounts, and what of them its online sale holds
            $whole = $this->wanted($part, $order, true);
            $booked = $whole !== null ? $whole['subtotal'] + $whole['gst'] : 0;
            $all = Num::toInt((string) $part->subtotal, Num::MONEY) - Num::toInt((string) ($part->shop_discount ?? '0'), Num::MONEY);
            $split = RefundSplit::of($part, (float) $dispute->amount_resolved, $part->paidSubtotal(), $part->netSubtotal(), RefundSplit::before($part, 'dispute', (int) $dispute->getKey()));
        }
        if ($booked <= 0 || $all <= 0) {
            return 0;
        }
        // What the shop gave back for the goods: the adjustment less its own delivery charge refunded
        $goods = max(0, abs($amount) - self::laari($split['shop_delivery']));
        $share = Num::divideRounded($goods * min($booked, $all), $all);

        return $amount < 0 ? -$share : $share;
    }

    /** What the customer paid for an order line after the shop's own discounts, in laari (what the shop earns on). */
    protected static function lineNet(OrderItem $line): int
    {
        return Num::toInt((string) $line->price, Num::MONEY) * (int) $line->quantity - Num::toInt((string) $line->shopDiscount(), Num::MONEY);
    }

    /** The GST in a Business tools fee: claimed when iruali charged it (its receipt shows it) and the shop is registered. */
    protected function feeGst(SellerAdjustment $fee, int $amount): int
    {
        if ($fee->shop_feature_charge_id === null || DocService::gstBasis() <= 0) {
            return 0;
        }

        return max(0, min($amount, self::laari(ShopFeatureCharge::query()->whereKey($fee->shop_feature_charge_id)->value('gst_amount'))));
    }

    /** What iruali has paid that no online sale has taken yet, in laari. */
    protected function credit(Party $party): int
    {
        $payments = fn () => Payment::query()->where('party_id', $party->getKey())->where('direction', 'in')->whereNull('voided_at')->whereNull('against');
        $paid = self::laari($payments()->toBase()->selectRaw('COALESCE(SUM(amount), 0) AS a')->value('a'));
        $used = self::laari(PaymentDoc::query()->whereIn('payment_id', $payments()->select('id'))->toBase()->selectRaw('COALESCE(SUM(amount), 0) AS a')->value('a'));

        return max(0, $paid - $used);
    }

    /**
     * Part of what iruali owes, settled without money reaching the bank (a fee or a refund it took from the
     * payout): a payment from iruali into that account, shared over its online sales like any other.
     *
     * @param  list<array{account: string, debit: int}>  $debits
     */
    protected function setOff(Party $party, int $amount, Carbon $day, string $account, array $debits, string $reference, string $note): void
    {
        $payment = Payment::query()->create([
            'party_id' => $party->getKey(),
            'direction' => 'in',
            'amount' => Num::toDecimal($amount, Num::MONEY),
            'date' => $day->toDateString(),
            'account_id' => $this->books->account($account)->getKey(),
            'method' => 'other',
            'reference' => $reference,
            'note' => mb_substr($note, 0, 300),
            'created_by' => auth()->id(),
        ]);
        $entry = $this->books->post($day, $note, array_merge($debits, [['account' => 'receivable', 'party' => $party, 'credit' => $amount]]), 'payment', (int) $payment->getKey());
        $payment->forceFill(['entry_id' => $entry->getKey()])->save();
    }

    protected static function laari(mixed $amount): int
    {
        return Num::toInt((string) ($amount ?? '0'), Num::MONEY);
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
     * $whole: as if nothing had come back (what its payout paid for it: a return is one of its adjustments).
     *
     * @return array{rows: list<array<string, mixed>>, subtotal: int, gst: int, commission: int, commission_gst: int, total: int}|null
     */
    protected function wanted(SellerOrder $part, Order $order, bool $whole = false): ?array
    {
        $lines = OrderItem::query()->where('order_id', $order->getKey())->with(['product' => fn ($q) => $q->withTrashed()])->orderBy('id')->get()
            ->filter(fn (OrderItem $line) => $line->product !== null && (int) $line->product->seller_id === (int) $part->seller_id);
        $registered = (bool) $part->gst_registered;
        $rate = (float) $part->gst_rate;
        $rows = [];
        $gross = $subtotal = $gst = 0;
        foreach ($lines as $line) {
            $moves = self::lineMoves((int) $line->getKey());
            $sold = $whole ? $moves['out'] : $moves['out'] - $moves['back'];
            $taken = self::taken($line);
            if ($moves['out'] <= 0 || $sold <= 0 || $taken <= 0 || (int) $line->quantity <= 0) {
                continue; // nothing went out (not linked then, or refused), or all of it came back
            }
            $units = min($taken, Num::divideRounded($taken * $sold, $moves['out']));
            if ($units <= 0) {
                continue;
            }
            // What the customer paid for these units after the shop's own discounts (what the shop earns on)
            $lineNet = self::lineNet($line);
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
        $day = $this->bookingDay();
        $doc = new Doc(['kind' => 'sale', 'party_id' => $party->getKey(), 'date' => $day->toDateString(), 'note' => $label, 'source_type' => self::SOURCE, 'source_id' => $part->getKey()]);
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
        $entry = $this->books->post($day, $label, $lines, 'doc', (int) $doc->getKey());
        $doc->forceFill(['entry_id' => $entry->getKey()])->save();
    }

    /**
     * Void an online sale on today's date (a refund belongs to the day it happens; the first open day when
     * today is closed): the opposite entry, and what had been paid on it goes back to the person as credit
     * for the sale made again.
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
            $this->books->post($this->bookingDay(), __('Voided :number: :reason', ['number' => $doc->number, 'reason' => $reason]), $lines, 'doc', (int) $doc->getKey());
        }
        $doc->payments()->delete();
        $doc->forceFill(['status' => 'void', 'paid' => '0.00', 'voided_at' => now(), 'void_reason' => mb_substr($reason, 0, 200)])->save();
    }
}
