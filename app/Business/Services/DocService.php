<?php

namespace App\Business\Services;

use App\Business\Models\Account;
use App\Business\Models\Doc;
use App\Business\Models\DocLine;
use App\Business\Models\Entry;
use App\Business\Models\Expense;
use App\Business\Models\Item;
use App\Business\Models\Party;
use App\Business\Models\StockMove;
use App\Business\Models\TripOutput;
use App\Business\Support\BusinessContext;
use App\Business\Support\Num;
use App\Models\ShopTaxProfile;
use App\Models\User;
use App\Services\GstService;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Purchases (docs/BUSINESS_TOOLS_BUILD.md, part 4): numbered in the shop's own series, the stock
 * received at what each line cost, booked against what is owed to the supplier, and paid now or
 * later. Never changed once posted: voided, which takes the stock back out at the cost it came in at
 * and reverses the entry.
 */
class DocService
{
    public function __construct(protected Books $books, protected StockLedger $ledger, protected PaymentService $payments) {}

    /** The GST rate in hundredths of a percent (800 for 8%) when the shop is GST-registered; 0 otherwise. */
    public static function gstBasis(): int
    {
        $profile = ShopTaxProfile::forUser(BusinessContext::requireShopId());

        return $profile !== null && $profile->isRegistered() ? (int) round(app(GstService::class)->rate() * 100) : 0;
    }

    /**
     * Post a purchase.
     *
     * @param  list<array{item_id?: ?int, description?: ?string, quantity: int, unit_price: ?int, gst?: bool, account?: ?Account}>  $lines  quantity in thousandths, price in laari before GST (entered every time)
     * @param  array{paid: int, account: Account, method?: string, reference?: ?string}|null  $paidNow
     */
    public function purchase(Party $supplier, CarbonInterface|string $date, array $lines, ?CarbonInterface $due = null, ?string $supplierRef = null, ?string $note = null, ?array $paidNow = null, ?User $by = null): Doc
    {
        if (Party::query()->whereKey($supplier->getKey())->doesntExist()) {
            throw new BooksException('That supplier is not one of this shop\'s.');
        }
        $built = $this->build($lines, false);
        $day = Carbon::parse($date)->startOfDay();

        return DB::transaction(function () use ($supplier, $day, $built, $due, $supplierRef, $note, $paidNow, $by) {
            $doc = new Doc(['kind' => 'purchase', 'party_id' => $supplier->getKey(), 'date' => $day->toDateString(), 'supplier_ref' => $supplierRef, 'note' => $note, 'created_by' => $by?->getKey() ?? auth()->id()]);
            $seq = $this->nextSeq('purchase');
            $paid = $paidNow['paid'] ?? 0;
            $doc->forceFill([
                'seq' => $seq,
                'number' => 'P-'.str_pad((string) $seq, 6, '0', STR_PAD_LEFT),
                'status' => 'posted',
                'subtotal' => Num::toDecimal($built['subtotal'], Num::MONEY),
                'gst' => Num::toDecimal($built['gst'], Num::MONEY),
                'total' => Num::toDecimal($built['total'], Num::MONEY),
                'due_date' => $paid >= $built['total'] ? null : ($due ?? $day->copy()->addDays((int) ($supplier->terms_days ?? 0)))->toDateString(),
            ])->save();

            $stock = 0;
            $others = []; // account id => [account, laari]: plain lines, each to its expense account
            foreach ($built['lines'] as $i => $line) {
                $row = $doc->lines()->create($line['row'] + ['sort' => $i]);
                $item = $line['item'];
                if ($item !== null && $item->tracks_stock) {
                    $move = $this->ledger->move($item, $line['quantity'], 'receipt', $day, null, 'doc:'.$doc->getKey().':'.$row->getKey(), $doc->number, 'doc', $doc->getKey(), null, $by, $line['total']);
                    $row->forceFill(['stock_move_id' => $move->getKey()])->save();
                    $stock += $line['total'];
                } else {
                    $account = $line['account'] ?? $this->books->account('expense.other');
                    $others[$account->getKey()] = [$account, ($others[$account->getKey()][1] ?? 0) + $line['total']];
                }
            }

            $entryLines = [];
            if ($stock > 0) {
                $entryLines[] = ['account' => 'stock', 'debit' => $stock];
            }
            foreach ($others as [$account, $laari]) {
                if ($laari > 0) {
                    $entryLines[] = ['account' => $account, 'debit' => $laari];
                }
            }
            if ($built['gst'] > 0) {
                $entryLines[] = ['account' => 'gst_purchases', 'debit' => $built['gst']];
            }
            $entryLines[] = ['account' => 'payable', 'party' => $supplier, 'credit' => $built['total']];
            $entry = $this->books->post($day, __('Purchase :number from :name', ['number' => $doc->number, 'name' => $supplier->name]), $entryLines, 'doc', $doc->getKey(), $by);
            $doc->forceFill(['entry_id' => $entry->getKey()])->save();

            if ($paid > 0 && $paidNow !== null) {
                $this->payments->record($supplier, 'out', $paid, $day, $paidNow['account'], $paidNow['method'] ?? 'cash', $paidNow['reference'] ?? null, null, [$doc->getKey()], $by);
            } else {
                $this->payments->applyCredit($supplier, 'out');
            }

            return $doc->refresh();
        });
    }

    /**
     * Post an invoice (part 5): the stock leaves at its average cost (kept on the line, so the profit is
     * the price less that cost), booked as sales, cost of goods sold, owed by the customer, and GST on
     * sales when the shop is registered. A GST-registered shop's invoice takes the next number of its
     * iruali invoice series; others number S-000001. No customer: a cash sale, paid in full now.
     *
     * $within runs in the same transaction once the invoice is posted (a trip's catch line records it),
     * so a caller never wraps sale() in a transaction of its own (see GstService::withShopInvoiceNumber).
     *
     * @param  list<array{item_id?: ?int, description?: ?string, quantity: int, unit_price: ?int, gst?: bool}>  $lines  a null price takes the item's sale price
     * @param  array{paid: int, account: Account, method?: string, reference?: ?string}|null  $paidNow
     * @param  (\Closure(Doc): mixed)|null  $within
     */
    public function sale(?Party $customer, CarbonInterface|string $date, array $lines, ?CarbonInterface $due = null, ?string $note = null, ?array $paidNow = null, bool $overLimitAllowed = false, ?User $by = null, ?\Closure $within = null): Doc
    {
        if ($customer !== null && Party::query()->whereKey($customer->getKey())->doesntExist()) {
            throw new BooksException('That customer is not one of this shop\'s.');
        }
        $built = $this->build($lines, true);
        if ($customer === null) {
            // A cash sale is paid in full now, into the account given
            if ($paidNow === null) {
                throw new BooksException(__('A cash sale is paid now: pick the account the money went into.'));
            }
            $paidNow['paid'] = $built['total'];
        }
        $paid = $paidNow['paid'] ?? 0;
        if ($paid > $built['total']) {
            throw new BooksException(__('Paid now cannot be more than the total.'));
        }
        if ($customer !== null && ! $overLimitAllowed && ($limit = Num::toInt((string) ($customer->credit_limit ?? '0'), Num::MONEY)) > 0) {
            $owed = $this->books->partyBalanceIn('receivable', $customer) + $built['total'] - $paid;
            if ($owed > $limit) {
                throw new CreditLimitException(__(':name would owe :owed, over their limit of :limit.', ['name' => $customer->name, 'owed' => \App\Support\Money::format($owed / 100), 'limit' => \App\Support\Money::format($limit / 100)]));
            }
        }
        $day = Carbon::parse($date)->startOfDay();
        $post = function (?int $taxSequence, ?string $taxNumber) use ($customer, $day, $built, $due, $note, $paidNow, $by, $within): Doc {
            $doc = $this->postSale($customer, $day, $built, $due, $note, $paidNow, $taxSequence, $taxNumber, $by);
            if ($within !== null) {
                $within($doc);
            }

            return $doc;
        };

        // A registered shop's tax invoices are one unbroken series with its iruali invoices
        return self::gstBasis() > 0
            ? app(GstService::class)->withShopInvoiceNumber(BusinessContext::requireShopId(), fn (int $sequence, string $number) => $post($sequence, $number))
            : DB::transaction(fn () => $post(null, null));
    }

    /**
     * @param  array{lines: list<array{row: array<string, mixed>, item: ?Item, account: ?Account, quantity: int, total: int}>, subtotal: int, gst: int, total: int}  $built
     * @param  array{paid: int, account: Account, method?: string, reference?: ?string}|null  $paidNow
     */
    protected function postSale(?Party $customer, Carbon $day, array $built, ?CarbonInterface $due, ?string $note, ?array $paidNow, ?int $taxSequence, ?string $taxNumber, ?User $by): Doc
    {
        $doc = new Doc(['kind' => 'sale', 'party_id' => $customer?->getKey(), 'date' => $day->toDateString(), 'note' => $note, 'created_by' => $by?->getKey() ?? auth()->id()]);
        $seq = $this->nextSeq('sale');
        $paid = $paidNow['paid'] ?? 0;
        $doc->forceFill([
            'seq' => $seq,
            'number' => $taxNumber ?? 'S-'.str_pad((string) $seq, 6, '0', STR_PAD_LEFT),
            'tax_sequence' => $taxSequence,
            'status' => 'posted',
            'subtotal' => Num::toDecimal($built['subtotal'], Num::MONEY),
            'gst' => Num::toDecimal($built['gst'], Num::MONEY),
            'total' => Num::toDecimal($built['total'], Num::MONEY),
            'paid' => $customer === null ? Num::toDecimal($built['total'], Num::MONEY) : '0.00',
            'due_date' => $paid >= $built['total'] ? null : ($due ?? $day->copy()->addDays((int) $customer?->terms_days))->toDateString(),
        ])->save();

        $cost = 0;
        foreach ($built['lines'] as $i => $line) {
            $row = $doc->lines()->create($line['row'] + ['sort' => $i]);
            $item = $line['item'];
            if ($item !== null && $item->tracks_stock) {
                $move = $this->ledger->move($item, -$line['quantity'], 'issue', $day, null, 'doc:'.$doc->getKey().':'.$row->getKey(), $doc->number, 'doc', $doc->getKey(), null, $by);
                $lineCost = abs(Num::toInt((string) $move->value, Num::MONEY));
                $row->forceFill(['stock_move_id' => $move->getKey(), 'cost' => Num::toDecimal($lineCost, Num::MONEY)])->save();
                $cost += $lineCost;
            }
        }

        $entryLines = $customer !== null
            ? [['account' => 'receivable', 'party' => $customer, 'debit' => $built['total']]]
            : [['account' => $paidNow['account'] ?? 'cash', 'debit' => $built['total']]];
        if ($built['subtotal'] > 0) {
            $entryLines[] = ['account' => 'sales', 'credit' => $built['subtotal']];
        }
        if ($built['gst'] > 0) {
            $entryLines[] = ['account' => 'gst_sales', 'credit' => $built['gst']];
        }
        if ($cost > 0) {
            $entryLines[] = ['account' => 'cogs', 'debit' => $cost];
            $entryLines[] = ['account' => 'stock', 'credit' => $cost];
        }
        $label = $customer !== null ? __('Invoice :number to :name', ['number' => $doc->number, 'name' => $customer->name]) : __('Cash sale :number', ['number' => $doc->number]);
        $entry = $this->books->post($day, $label, $entryLines, 'doc', $doc->getKey(), $by);
        $doc->forceFill(['entry_id' => $entry->getKey()])->save();

        // A linked customer gets it in their inbox as a bill to confirm (part 12)
        app(ConnectionService::class)->sentInvoice($doc);
        if ($customer !== null) {
            if ($paid > 0 && $paidNow !== null) {
                $this->payments->record($customer, 'in', $paid, $day, $paidNow['account'], $paidNow['method'] ?? 'cash', $paidNow['reference'] ?? null, null, [$doc->getKey()], $by);
            } else {
                $this->payments->applyCredit($customer, 'in');
            }
        }

        return $doc->refresh();
    }

    /** An invoice's profit in laari: the price before GST less what its stock cost when it left. */
    public static function profit(Doc $doc): int
    {
        $cost = $doc->lines->sum(fn (DocLine $line) => Num::toInt((string) ($line->cost ?? '0'), Num::MONEY));

        return Num::toInt((string) $doc->subtotal, Num::MONEY) - $cost;
    }

    /**
     * Why a document cannot be voided on its own, or null: one made by another record (an expense's
     * purchase, a trip's sale, an online order) is undone through that record, which passes $bySource.
     */
    public static function ownedBy(Doc $doc): ?string
    {
        return match (true) {
            Expense::query()->where('doc_id', $doc->getKey())->exists() => __('This purchase was made by an expense: undo it from Money, Expenses.'),
            TripOutput::query()->where('doc_id', $doc->getKey())->exists() => __('This invoice is part of a trip: remove it on the trip\'s page while the trip is open.'),
            $doc->source_type !== null => __('This was made automatically and cannot be voided here.'),
            default => null,
        };
    }

    /**
     * Void a document: stock that came in goes back out at what it came in at, the entry is reversed,
     * and what had been paid on it stays with the person as credit. When some of that stock has since
     * gone out at another average, taking it back at its cost would leave the item with value but no
     * stock, or worth less than nothing: it goes out at its share instead, and the difference is booked
     * as a stock gain or loss.
     */
    public function void(Doc $doc, string $reason, ?User $by = null, bool $bySource = false): void
    {
        if (trim($reason) === '') {
            throw new BooksException(__('Say why it is voided.'));
        }
        DB::transaction(function () use ($doc, $reason, $by, $bySource) {
            $locked = Doc::query()->whereKey($doc->getKey())->lockForUpdate()->first();
            if ($locked === null || $locked->status !== 'posted') {
                throw new BooksException(__('Only a posted document can be voided.'));
            }
            if (! $bySource && ($owner = self::ownedBy($locked)) !== null) {
                throw new BooksException($owner);
            }
            if ($this->books->isClosed($locked->date)) {
                throw new BooksException(__('The books are closed for that day: it cannot be voided.'));
            }
            $difference = 0; // laari the stock went out at less (or more) than it came in at
            foreach ($locked->lines()->whereNotNull('stock_move_id')->get() as $line) {
                $move = StockMove::query()->find($line->stock_move_id);
                $item = $line->item_id !== null ? Item::query()->find($line->item_id) : null;
                if ($move === null || $item === null) {
                    continue;
                }
                $quantity = Num::toInt((string) $move->quantity, Num::QUANTITY);
                $value = abs(Num::toInt((string) $move->value, Num::MONEY));
                $back = $this->ledger->move($item, -$quantity, $move->kind, $locked->date, null, 'void:doc:'.$locked->getKey().':'.$line->getKey(), __('Voided :number', ['number' => $locked->number]), 'doc', $locked->getKey(), null, $by, $value);
                $difference += $value - abs(Num::toInt((string) $back->value, Num::MONEY));
            }
            if ($locked->entry_id !== null && ($entry = Entry::query()->find($locked->entry_id)) !== null) {
                $this->books->reverse($entry, __('Voided :number: :reason', ['number' => $locked->number, 'reason' => $reason]), $by);
            }
            if ($difference !== 0) {
                // The reversal took the stock out at its cost; the stock really went out at its share
                $this->books->post($locked->date, __('Stock difference on voiding :number', ['number' => $locked->number]), $difference > 0
                    ? [['account' => 'stock', 'debit' => $difference], ['account' => 'stock_change', 'credit' => $difference]]
                    : [['account' => 'stock_change', 'debit' => -$difference], ['account' => 'stock', 'credit' => -$difference]], 'doc', $locked->getKey(), $by);
            }
            $locked->payments()->delete();
            $locked->forceFill(['status' => 'void', 'paid' => '0.00', 'voided_at' => now(), 'void_reason' => mb_substr($reason, 0, 200)])->save();
            if (($party = Party::query()->find($locked->party_id)) !== null) {
                $this->payments->applyCredit($party, $locked->kind === 'purchase' ? 'out' : 'in');
            }
        });
        app(ConnectionService::class)->withdrawn($doc); // part 12: a linked shop can no longer confirm it (never fails the void)
    }

    /** The next number in the shop's series for a kind (the unique index stops two taking the same). */
    protected function nextSeq(string $kind): int
    {
        return (int) (Doc::query()->where('kind', $kind)->lockForUpdate()->max('seq') ?? 0) + 1;
    }

    /**
     * What lines come to, before anything is posted (a summary to check first, or the whole amount paid now):
     * priced and taxed exactly as posting them would be. Throws BooksException for lines that cannot be posted.
     *
     * @param  list<array{item_id?: ?int, description?: ?string, quantity: int, unit_price: ?int, gst?: bool}>  $lines
     * @return array{subtotal: int, gst: int, total: int} laari
     */
    public function totals(array $lines, bool $sale): array
    {
        $built = $this->build($lines, $sale);

        return ['subtotal' => $built['subtotal'], 'gst' => $built['gst'], 'total' => $built['total']];
    }

    /**
     * Lines checked and priced: each line's total before GST, its GST, and the document's totals. A
     * sale line without a price takes the item's sale price; a purchase line always needs one.
     *
     * @param  list<array{item_id?: ?int, description?: ?string, quantity: int, unit_price: ?int, gst?: bool, account?: ?Account}>  $lines
     * @return array{lines: list<array{row: array<string, mixed>, item: ?Item, account: ?Account, quantity: int, total: int}>, subtotal: int, gst: int, total: int}
     */
    protected function build(array $lines, bool $salePrices): array
    {
        $basis = self::gstBasis();
        $out = [];
        $subtotal = $gst = 0;
        foreach ($lines as $line) {
            $item = isset($line['item_id']) && $line['item_id'] ? Item::query()->find($line['item_id']) : null;
            if (isset($line['item_id']) && $line['item_id'] && $item === null) {
                throw new BooksException('That item is not one of this shop\'s.');
            }
            $description = trim((string) ($line['description'] ?? '')) ?: (string) $item?->name;
            if ($description === '') {
                throw new BooksException(__('Each line needs an item or a description.'));
            }
            $price = $line['unit_price'] ?? ($salePrices && $item?->sale_price !== null ? Num::toInt((string) $item->sale_price, Num::MONEY) : null);
            if ($line['quantity'] <= 0 || $price === null || $price < 0) {
                throw new BooksException(__('Each line needs a quantity above zero and a price.'));
            }
            $total = Num::lineTotal($price, $line['quantity']);
            // No 'gst' on the line: the item's own setting (a line with no item has none)
            $lineGst = $basis > 0 && ($line['gst'] ?? ($item !== null && (bool) $item->gst_applies)) ? Num::divideRounded($total * $basis, 10000) : 0;
            $subtotal += $total;
            $gst += $lineGst;
            $out[] = [
                'row' => [
                    'item_id' => $item?->getKey(),
                    'description' => mb_substr($description, 0, 200),
                    'quantity' => Num::toDecimal($line['quantity'], Num::QUANTITY),
                    'unit' => $item?->unit,
                    'unit_price' => Num::toDecimal($price, Num::MONEY),
                    'gst_rate' => Num::toDecimal($lineGst > 0 ? $basis : 0, Num::MONEY),
                    'line_total' => Num::toDecimal($total, Num::MONEY),
                    'gst' => Num::toDecimal($lineGst, Num::MONEY),
                ],
                'item' => $item,
                'account' => $line['account'] ?? null,
                'quantity' => $line['quantity'],
                'total' => $total,
            ];
        }
        if ($out === []) {
            throw new BooksException(__('Add at least one line.'));
        }
        if ($subtotal + $gst > Num::MAX_MONEY) {
            throw new BooksException(__('That number is too large.'));
        }
        if ($subtotal + $gst <= 0) {
            throw new BooksException(__('The total must be above zero.'));
        }

        return ['lines' => $out, 'subtotal' => $subtotal, 'gst' => $gst, 'total' => $subtotal + $gst];
    }
}
