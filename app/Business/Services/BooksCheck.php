<?php

namespace App\Business\Services;

use App\Business\Models\Account;
use App\Business\Models\EntryLine;
use App\Business\Support\Num;

/**
 * The proofs that a shop's books are right (docs/BUSINESS_TOOLS_BUILD.md → "Checking itself"), for the
 * shop BusinessContext has set. Each proof that fails gives one plain line; none means all is well.
 *
 * Part 2 has the first two:
 *  1. every entry balances, and so the whole books do;
 *  2. the stock account equals the value of the stock moves (part 3 adds the moves: until then there
 *     are none, so the stock account must be zero).
 * Later parts add: every stock level equals the sum of its moves; what each person owes equals their
 * documents less their payments.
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

        return $problems;
    }

    /** The value of every stock move, in laari. Part 3 adds stock moves; there are none before it. */
    protected function stockMovesValue(): int
    {
        return 0;
    }
}
