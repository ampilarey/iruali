<?php

namespace App\Business\Services;

use App\Business\Models\Account;
use App\Business\Models\Doc;
use App\Business\Models\Entry;
use App\Business\Models\Item;
use App\Business\Models\Party;
use App\Business\Models\StockMove;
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
     * @param  list<array{item_id?: ?int, description?: ?string, quantity: int, unit_price: int, gst?: bool}>  $lines  quantity in thousandths, price in laari before GST
     * @param  array{paid: int, account: Account, method?: string, reference?: ?string}|null  $paidNow
     */
    public function purchase(Party $supplier, CarbonInterface|string $date, array $lines, ?CarbonInterface $due = null, ?string $supplierRef = null, ?string $note = null, ?array $paidNow = null, ?User $by = null): Doc
    {
        if (Party::query()->whereKey($supplier->getKey())->doesntExist()) {
            throw new BooksException('That supplier is not one of this shop\'s.');
        }
        $built = $this->build($lines);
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

            $stock = $other = 0;
            foreach ($built['lines'] as $i => $line) {
                $row = $doc->lines()->create($line['row'] + ['sort' => $i]);
                $item = $line['item'];
                if ($item !== null && $item->tracks_stock) {
                    $move = $this->ledger->move($item, $line['quantity'], 'receipt', $day, null, 'doc:'.$doc->getKey().':'.$row->getKey(), $doc->number, 'doc', $doc->getKey(), null, $by, $line['total']);
                    $row->forceFill(['stock_move_id' => $move->getKey()])->save();
                    $stock += $line['total'];
                } else {
                    $other += $line['total'];
                }
            }

            $entryLines = [];
            if ($stock > 0) {
                $entryLines[] = ['account' => 'stock', 'debit' => $stock];
            }
            if ($other > 0) {
                $entryLines[] = ['account' => 'expense.other', 'debit' => $other];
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
     * Void a document: stock that came in goes back out at what it came in at, the entry is reversed,
     * and what had been paid on it stays with the person as credit.
     */
    public function void(Doc $doc, string $reason, ?User $by = null): void
    {
        if (trim($reason) === '') {
            throw new BooksException(__('Say why it is voided.'));
        }
        DB::transaction(function () use ($doc, $reason, $by) {
            $locked = Doc::query()->whereKey($doc->getKey())->lockForUpdate()->first();
            if ($locked === null || $locked->status !== 'posted') {
                throw new BooksException(__('Only a posted document can be voided.'));
            }
            if ($this->books->isClosed($locked->date)) {
                throw new BooksException(__('The books are closed for that day: it cannot be voided.'));
            }
            foreach ($locked->lines()->whereNotNull('stock_move_id')->get() as $line) {
                $move = StockMove::query()->find($line->stock_move_id);
                $item = $line->item_id !== null ? Item::query()->find($line->item_id) : null;
                if ($move === null || $item === null) {
                    continue;
                }
                $quantity = Num::toInt((string) $move->quantity, Num::QUANTITY);
                $value = abs(Num::toInt((string) $move->value, Num::MONEY));
                $this->ledger->move($item, -$quantity, $move->kind, $locked->date, null, 'void:doc:'.$locked->getKey().':'.$line->getKey(), __('Voided :number', ['number' => $locked->number]), 'doc', $locked->getKey(), null, $by, $value);
            }
            if ($locked->entry_id !== null && ($entry = Entry::query()->find($locked->entry_id)) !== null) {
                $this->books->reverse($entry, __('Voided :number: :reason', ['number' => $locked->number, 'reason' => $reason]), $by);
            }
            $locked->payments()->delete();
            $locked->forceFill(['status' => 'void', 'paid' => '0.00', 'voided_at' => now(), 'void_reason' => mb_substr($reason, 0, 200)])->save();
            if (($party = Party::query()->find($locked->party_id)) !== null) {
                $this->payments->applyCredit($party, $locked->kind === 'purchase' ? 'out' : 'in');
            }
        });
    }

    /** The next number in the shop's series for a kind (the unique index stops two taking the same). */
    protected function nextSeq(string $kind): int
    {
        return (int) (Doc::query()->where('kind', $kind)->lockForUpdate()->max('seq') ?? 0) + 1;
    }

    /**
     * Lines checked and priced: each line's total before GST, its GST, and the document's totals.
     *
     * @param  list<array{item_id?: ?int, description?: ?string, quantity: int, unit_price: int, gst?: bool}>  $lines
     * @return array{lines: list<array{row: array<string, mixed>, item: ?Item, quantity: int, total: int}>, subtotal: int, gst: int, total: int}
     */
    protected function build(array $lines): array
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
            if ($line['quantity'] <= 0 || $line['unit_price'] < 0) {
                throw new BooksException(__('Each line needs a quantity above zero and a price.'));
            }
            $total = Num::lineTotal($line['unit_price'], $line['quantity']);
            $lineGst = $basis > 0 && ($line['gst'] ?? false) ? Num::divideRounded($total * $basis, 10000) : 0;
            $subtotal += $total;
            $gst += $lineGst;
            $out[] = [
                'row' => [
                    'item_id' => $item?->getKey(),
                    'description' => mb_substr($description, 0, 200),
                    'quantity' => Num::toDecimal($line['quantity'], Num::QUANTITY),
                    'unit' => $item?->unit,
                    'unit_price' => Num::toDecimal($line['unit_price'], Num::MONEY),
                    'gst_rate' => Num::toDecimal($lineGst > 0 ? $basis : 0, Num::MONEY),
                    'line_total' => Num::toDecimal($total, Num::MONEY),
                    'gst' => Num::toDecimal($lineGst, Num::MONEY),
                ],
                'item' => $item,
                'quantity' => $line['quantity'],
                'total' => $total,
            ];
        }
        if ($out === []) {
            throw new BooksException(__('Add at least one line.'));
        }
        if ($subtotal + $gst <= 0) {
            throw new BooksException(__('The total must be above zero.'));
        }

        return ['lines' => $out, 'subtotal' => $subtotal, 'gst' => $gst, 'total' => $subtotal + $gst];
    }
}
