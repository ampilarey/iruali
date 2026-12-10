<?php

namespace App\Business\Services;

use App\Business\Models\Batch;
use App\Business\Models\BatchLine;
use App\Business\Models\Item;
use App\Business\Models\StockMove;
use App\Business\Support\Num;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Processing (docs/BUSINESS_TOOLS_BUILD.md, part 9): a batch issues its inputs and receives its outputs
 * in one transaction. The cost of what went in (the value its stock moves took out, with their sign) is
 * spread over what came out by weight, or by a share set per output, to the laari (largest remainder);
 * waste carries no cost. "By weight" adds quantities, so it needs the outputs in one unit. The stock's
 * value does not change, so posting needs no book entry. A void takes the outputs back out first, then
 * puts the inputs back, each at the value it moved at; an output partly sold since at a mixed average
 * goes out at its share instead, and only then is the difference booked, as a stock gain or loss.
 */
class ProcessingService
{
    public function __construct(protected StockLedger $ledger, protected Books $books) {}

    /**
     * @param  list<array{item: Item, quantity: int}>  $inputs  quantities in thousandths
     * @param  list<array{item: Item, quantity: int, share?: ?string}>  $outputs
     * @param  list<array{item?: ?Item, description?: ?string, quantity: int}>  $waste
     */
    public function post(CarbonInterface|string $date, array $inputs, array $outputs, array $waste = [], string $method = 'weight', ?string $note = null, ?User $by = null): Batch
    {
        if ($inputs === [] || $outputs === []) {
            throw new BooksException(__('A batch needs at least one item in and one item out.'));
        }
        foreach (array_merge($inputs, $outputs) as $line) {
            if ($line['quantity'] <= 0) {
                throw new BooksException(__('Each line needs a quantity above zero.'));
            }
        }
        $method = $method === 'share' ? 'share' : 'weight';
        if ($method === 'weight' && count(array_unique(array_map(fn (array $o) => (string) $o['item']->unit, $outputs))) > 1) {
            throw new BooksException(__('What came out is in different units, so it cannot be weighed together: spread the cost by share instead.'));
        }
        $weights = array_map(fn (array $o) => $method === 'share' ? Num::toInt((string) ($o['share'] ?? '0'), Num::MONEY) : $o['quantity'], $outputs);
        if (array_sum($weights) <= 0 || min($weights) < 0) {
            throw new BooksException(__('Give each output a share of the cost (the shares cannot all be zero).'));
        }
        $day = Carbon::parse($date)->startOfDay();
        if ($this->books->isClosed($day)) {
            throw new BooksException(__('The books are closed for that day: nothing can be entered on or before it.'));
        }

        return DB::transaction(function () use ($day, $inputs, $outputs, $waste, $method, $note, $by, $weights) {
            $batch = Batch::query()->create(['date' => $day->toDateString(), 'method' => $method, 'note' => $note !== null ? mb_substr($note, 0, 300) : null, 'created_by' => $by?->getKey() ?? auth()->id()]);
            $value = 0;
            foreach ($inputs as $line) {
                $row = $batch->lines()->create(['direction' => 'in', 'item_id' => $line['item']->getKey(), 'quantity' => Num::toDecimal($line['quantity'], Num::QUANTITY)]);
                $move = $this->ledger->move($line['item'], -$line['quantity'], 'process_out', $day, null, 'batch:'.$batch->getKey().':'.$row->getKey(), __('Batch #:id', ['id' => $batch->getKey()]), 'batch', $batch->getKey(), null, $by);
                // What it took out of the stock's value. Below zero only when the item's stock is worth less
                // than nothing (stock below zero received again at a lower cost): that would make value from nothing
                $taken = -Num::toInt((string) $move->value, Num::MONEY);
                if ($taken < 0) {
                    throw new BooksException(__('The stock of :item is worth less than nothing, so it cannot be processed. Count it or correct its cost first.', ['item' => $line['item']->name]));
                }
                $this->keep($row, $move, $taken);
                $value += $taken;
            }
            $parts = Num::split($value, $weights);
            foreach ($outputs as $i => $line) {
                $row = $batch->lines()->create(['direction' => 'out', 'item_id' => $line['item']->getKey(), 'quantity' => Num::toDecimal($line['quantity'], Num::QUANTITY), 'share' => $method === 'share' ? ($line['share'] ?? null) : null]);
                $move = $this->ledger->move($line['item'], $line['quantity'], 'process_in', $day, null, 'batch:'.$batch->getKey().':'.$row->getKey(), __('Batch #:id', ['id' => $batch->getKey()]), 'batch', $batch->getKey(), null, $by, $parts[$i]);
                $this->keep($row, $move, Num::toInt((string) $move->value, Num::MONEY));
            }
            foreach ($waste as $line) {
                if ($line['quantity'] > 0) {
                    $batch->lines()->create(['direction' => 'waste', 'item_id' => isset($line['item']) ? $line['item']->getKey() : null, 'description' => isset($line['description']) ? mb_substr((string) $line['description'], 0, 200) : null, 'quantity' => Num::toDecimal($line['quantity'], Num::QUANTITY)]);
                }
            }

            return $batch->refresh();
        });
    }

    /**
     * Undo a batch: the outputs go back out first, then the inputs come back, each at the value it moved
     * at. An output that cannot go out at that value without leaving its item with value but no stock, or
     * worth less than nothing (some sold since at a mixed average), goes out at its share: the difference
     * is a stock gain or loss, so the stock account still equals the stock moves.
     */
    public function void(Batch $batch, ?User $by = null): void
    {
        DB::transaction(function () use ($batch, $by) {
            $locked = Batch::query()->whereKey($batch->getKey())->lockForUpdate()->first();
            if ($locked === null || $locked->status !== 'posted') {
                throw new BooksException(__('This batch has already been undone.'));
            }
            if ($this->books->isClosed($locked->date)) {
                throw new BooksException(__('The books are closed for that day: it cannot be undone.'));
            }
            $lines = $locked->lines()->reorder()->whereNotNull('stock_move_id')->orderByRaw("CASE WHEN direction = 'out' THEN 0 ELSE 1 END")->orderBy('id')->get();
            $difference = 0; // laari the outputs went out at less (or more) than they came in at
            foreach ($lines as $line) {
                $move = StockMove::query()->find($line->stock_move_id);
                $item = Item::query()->find($line->item_id);
                if ($move === null || $item === null) {
                    continue;
                }
                // The opposite move at the same value: an output (in at v) goes out at v; an input (out at -v) comes back at v
                $quantity = Num::toInt((string) $move->quantity, Num::QUANTITY);
                $exact = $quantity > 0 ? Num::toInt((string) $move->value, Num::MONEY) : -Num::toInt((string) $move->value, Num::MONEY);
                if ($exact < 0) {
                    throw new BooksException(__('This batch cannot be undone exactly. Correct the stock with a count instead.'));
                }
                $this->ledger->undoRevalue($move, $by);
                $back = $this->ledger->move($item, -$quantity, $move->kind, $locked->date, null, 'void:batch:'.$locked->getKey().':'.$line->getKey(), __('Batch #:id undone', ['id' => $locked->getKey()]), 'batch', $locked->getKey(), null, $by, $exact);
                if ($quantity > 0) { // an output going back out; an input coming back always comes in at its value
                    $difference += $exact + Num::toInt((string) $back->value, Num::MONEY);
                }
            }
            if ($difference !== 0) {
                $this->books->post($locked->date, __('Stock difference on undoing'), $difference > 0
                    ? [['account' => 'stock', 'debit' => $difference], ['account' => 'stock_change', 'credit' => $difference]]
                    : [['account' => 'stock_change', 'debit' => -$difference], ['account' => 'stock', 'credit' => -$difference]], 'batch', $locked->getKey(), $by);
            }
            $locked->forceFill(['status' => 'void', 'voided_at' => now()])->save();
        });
    }

    /**
     * Weight out over weight in, as a percentage with one decimal: only when everything in and out is in
     * one unit (kg and g never add up); null otherwise or when nothing went in.
     */
    public static function yield(Batch $batch): ?float
    {
        $lines = $batch->lines->whereIn('direction', ['in', 'out']);
        if ($lines->map(fn (BatchLine $l) => (string) $l->item?->unit)->unique()->count() !== 1) {
            return null;
        }
        $in = $batch->lines->where('direction', 'in')->sum(fn (BatchLine $l) => Num::toInt((string) $l->quantity, Num::QUANTITY));
        $out = $batch->lines->where('direction', 'out')->sum(fn (BatchLine $l) => Num::toInt((string) $l->quantity, Num::QUANTITY));

        return $in > 0 ? round($out * 100 / $in, 1) : null;
    }

    /** The line keeps its stock move and the value it carried (zero or more: taken out, or received). */
    protected function keep(BatchLine $row, StockMove $move, int $value): void
    {
        $quantity = abs(Num::toInt((string) $move->quantity, Num::QUANTITY));
        $row->forceFill(['stock_move_id' => $move->getKey(), 'value' => Num::toDecimal($value, Num::MONEY), 'unit_cost' => Num::toDecimal($quantity > 0 ? Num::divideRounded($value * 100000, $quantity) : 0, Num::COST)])->save();
    }
}
