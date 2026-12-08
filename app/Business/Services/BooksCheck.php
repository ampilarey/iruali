<?php

namespace App\Business\Services;

use App\Business\Models\Account;
use App\Business\Models\EntryLine;
use App\Business\Models\Item;
use App\Business\Models\StockLevel;
use App\Business\Models\StockMove;
use App\Business\Support\Num;

/**
 * The proofs that a shop's books are right (docs/BUSINESS_TOOLS_BUILD.md → "Checking itself"), for the
 * shop BusinessContext has set. Each proof that fails gives one plain line; none means all is well.
 *
 *  1. every entry balances, and so the whole books do;
 *  2. the stock account equals the value of the stock moves;
 *  3. every stock level, and every item's quantity and value, equals the sum of its moves.
 * Part 4 adds: what each person owes equals their documents less their payments.
 */
class BooksCheck
{
    public function __construct(protected Books $books) {}

    /** @return list<string> what is wrong, empty when nothing is */
    public function problems(): array
    {
        $problems = [];

        $unbalanced = EntryLine::query()->toBase()->select('entry_id')->groupBy('entry_id')
            ->havingRaw('SUM(debit) <> SUM(credit)')->pluck('entry_id')->all();
        if ($unbalanced !== []) {
            $problems[] = 'Entries that do not balance: #'.implode(', #', array_slice($unbalanced, 0, 20)).'.';
        }
        $totals = EntryLine::query()->toBase()->selectRaw('COALESCE(SUM(debit), 0) AS d, COALESCE(SUM(credit), 0) AS c')->first();
        $debits = Num::toInt((string) ($totals->d ?? '0'), Num::MONEY);
        $credits = Num::toInt((string) ($totals->c ?? '0'), Num::MONEY);
        if ($debits !== $credits) {
            $problems[] = 'The books do not balance: debits '.Num::toDecimal($debits, Num::MONEY).', credits '.Num::toDecimal($credits, Num::MONEY).'.';
        }

        if (Account::query()->where('key', 'stock')->exists()) {
            $stockAccount = $this->books->balance('stock');
            $stockMoves = $this->stockMovesValue();
            if ($stockAccount !== $stockMoves) {
                $problems[] = 'The stock account ('.Num::toDecimal($stockAccount, Num::MONEY).') does not equal the value of the stock moves ('.Num::toDecimal($stockMoves, Num::MONEY).').';
            }
        }

        // 3. Levels and item totals are the sums of their moves
        $byPlace = StockMove::query()->toBase()->selectRaw('item_id, location_id, SUM(quantity) AS q')->groupBy('item_id', 'location_id')->get()
            ->mapWithKeys(fn ($row) => [$row->item_id.':'.$row->location_id => Num::toInt((string) $row->q, Num::QUANTITY)]);
        foreach (StockLevel::query()->get() as $level) {
            $expected = $byPlace[$level->item_id.':'.$level->location_id] ?? 0;
            if (Num::toInt((string) $level->quantity, Num::QUANTITY) !== $expected) {
                $problems[] = 'Stock level of item #'.$level->item_id.' ('.$level->quantity.') does not equal its moves ('.Num::toDecimal($expected, Num::QUANTITY).').';
            }
        }
        $byItem = StockMove::query()->toBase()->selectRaw('item_id, SUM(quantity) AS q, SUM(value) AS v')->groupBy('item_id')->get()->keyBy('item_id');
        foreach (Item::query()->get() as $item) {
            $sums = $byItem[$item->getKey()] ?? null;
            if (Num::toInt((string) $item->stock_qty, Num::QUANTITY) !== Num::toInt((string) ($sums->q ?? '0'), Num::QUANTITY)
                || Num::toInt((string) $item->stock_value, Num::MONEY) !== Num::toInt((string) ($sums->v ?? '0'), Num::MONEY)) {
                $problems[] = 'Item #'.$item->getKey().' ('.$item->name.'): its quantity or value does not equal its moves.';
            }
        }

        return $problems;
    }

    /** The value of every stock move, in laari. */
    protected function stockMovesValue(): int
    {
        return Num::toInt((string) (StockMove::query()->toBase()->selectRaw('COALESCE(SUM(value), 0) AS v')->value('v') ?? '0'), Num::MONEY);
    }
}
