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
 * in one transaction. The cost of what went in is spread over what came out by weight, or by a share
 * set per output, to the laari (largest remainder); waste carries no cost. The stock's value does not
 * change, so no book entry is needed. A void puts both sides back at the values they moved at.
 */
class ProcessingService
{
    public function __construct(protected StockLedger $ledger) {}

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
        $weights = array_map(fn (array $o) => $method === 'share' ? Num::toInt((string) ($o['share'] ?? '0'), Num::MONEY) : $o['quantity'], $outputs);
        if (array_sum($weights) <= 0 || min($weights) < 0) {
            throw new BooksException(__('Give each output a share of the cost (the shares cannot all be zero).'));
        }
        $day = Carbon::parse($date)->startOfDay();

        return DB::transaction(function () use ($day, $inputs, $outputs, $waste, $method, $note, $by, $weights) {
            $batch = Batch::query()->create(['date' => $day->toDateString(), 'method' => $method, 'note' => $note !== null ? mb_substr($note, 0, 300) : null, 'created_by' => $by?->getKey() ?? auth()->id()]);
            $value = 0;
            foreach ($inputs as $line) {
                $row = $batch->lines()->create(['direction' => 'in', 'item_id' => $line['item']->getKey(), 'quantity' => Num::toDecimal($line['quantity'], Num::QUANTITY)]);
                $move = $this->ledger->move($line['item'], -$line['quantity'], 'process_out', $day, null, 'batch:'.$batch->getKey().':'.$row->getKey(), __('Batch #:id', ['id' => $batch->getKey()]), 'batch', $batch->getKey(), null, $by);
                $this->keep($row, $move);
                $value += abs(Num::toInt((string) $move->value, Num::MONEY));
            }
            $parts = Num::split($value, $weights);
            foreach ($outputs as $i => $line) {
                $row = $batch->lines()->create(['direction' => 'out', 'item_id' => $line['item']->getKey(), 'quantity' => Num::toDecimal($line['quantity'], Num::QUANTITY), 'share' => $method === 'share' ? ($line['share'] ?? null) : null]);
                $move = $this->ledger->move($line['item'], $line['quantity'], 'process_in', $day, null, 'batch:'.$batch->getKey().':'.$row->getKey(), __('Batch #:id', ['id' => $batch->getKey()]), 'batch', $batch->getKey(), null, $by, $parts[$i]);
                $this->keep($row, $move);
            }
            foreach ($waste as $line) {
                if ($line['quantity'] > 0) {
                    $batch->lines()->create(['direction' => 'waste', 'item_id' => isset($line['item']) ? $line['item']->getKey() : null, 'description' => isset($line['description']) ? mb_substr((string) $line['description'], 0, 200) : null, 'quantity' => Num::toDecimal($line['quantity'], Num::QUANTITY)]);
                }
            }

            return $batch->refresh();
        });
    }

    /** Undo a batch: the outputs go back out and the inputs come back, each at the value it moved at. */
    public function void(Batch $batch, ?User $by = null): void
    {
        DB::transaction(function () use ($batch, $by) {
            $locked = Batch::query()->whereKey($batch->getKey())->lockForUpdate()->first();
            if ($locked === null || $locked->status !== 'posted') {
                throw new BooksException(__('This batch has already been undone.'));
            }
            foreach ($locked->lines()->whereNotNull('stock_move_id')->orderByRaw("direction = 'in'")->get() as $line) {
                $move = StockMove::query()->find($line->stock_move_id);
                $item = Item::query()->find($line->item_id);
                if ($move === null || $item === null) {
                    continue;
                }
                $this->ledger->move($item, -Num::toInt((string) $move->quantity, Num::QUANTITY), $move->kind, $locked->date, null, 'void:batch:'.$locked->getKey().':'.$line->getKey(), __('Batch #:id undone', ['id' => $locked->getKey()]), 'batch', $locked->getKey(), null, $by, abs(Num::toInt((string) $move->value, Num::MONEY)));
            }
            $locked->forceFill(['status' => 'void', 'voided_at' => now()])->save();
        });
    }

    /** Weight out over weight in, as a percentage with one decimal (null when nothing went in). */
    public static function yield(Batch $batch): ?float
    {
        $in = $batch->lines->where('direction', 'in')->sum(fn (BatchLine $l) => Num::toInt((string) $l->quantity, Num::QUANTITY));
        $out = $batch->lines->where('direction', 'out')->sum(fn (BatchLine $l) => Num::toInt((string) $l->quantity, Num::QUANTITY));

        return $in > 0 ? round($out * 100 / $in, 1) : null;
    }

    protected function keep(BatchLine $row, StockMove $move): void
    {
        $value = abs(Num::toInt((string) $move->value, Num::MONEY));
        $quantity = abs(Num::toInt((string) $move->quantity, Num::QUANTITY));
        $row->forceFill(['stock_move_id' => $move->getKey(), 'value' => Num::toDecimal($value, Num::MONEY), 'unit_cost' => Num::toDecimal($quantity > 0 ? Num::divideRounded($value * 100000, $quantity) : 0, Num::COST)])->save();
    }
}
