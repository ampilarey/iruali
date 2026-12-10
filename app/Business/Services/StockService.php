<?php

namespace App\Business\Services;

use App\Business\Models\Entry;
use App\Business\Models\Item;
use App\Business\Models\Location;
use App\Business\Models\StockCount;
use App\Business\Models\StockCountLine;
use App\Business\Models\StockLevel;
use App\Business\Models\StockMove;
use App\Business\Support\Num;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Stock changes made on the Stock pages (docs/BUSINESS_TOOLS_BUILD.md, part 3), each a stock move and
 * its book entry in one transaction: opening stock against the owner's money; adjustments, waste and
 * a count's differences against "stock gain or loss".
 */
class StockService
{
    public function __construct(protected StockLedger $ledger, protected Books $books) {}

    /** Stock the shop had before Business tools, at what it cost. */
    public function opening(Item $item, int $quantity, int $unitCost, CarbonInterface|string $date, ?User $by = null): void
    {
        if ($quantity <= 0) {
            throw new BooksException('Opening stock needs a quantity above zero.');
        }
        DB::transaction(function () use ($item, $quantity, $unitCost, $date, $by) {
            // Once per item (a double tap posts it once); undone, it can be entered again
            Item::query()->whereKey($item->getKey())->lockForUpdate()->first();
            if (self::hasOpening((int) $item->getKey())) {
                throw new BooksException(__('The opening stock of :item is already in. Undo it on the item\'s page to enter it again.', ['item' => $item->name]));
            }
            $move = $this->ledger->move($item, $quantity, 'opening', $date, $unitCost, null, __('Opening stock'), 'item', $item->getKey(), null, $by);
            $value = Num::toInt((string) $move->value, Num::MONEY);
            if ($value > 0) {
                $this->books->post($date, __('Opening stock: :item', ['item' => $item->name]), [['account' => 'stock', 'debit' => $value], ['account' => 'owner', 'credit' => $value]], 'stock_move', $move->getKey(), $by);
            }
        });
    }

    /**
     * More or less than the books say (found, damaged, given away...): $quantity above zero adds (at
     * the average cost unless one is given), below zero takes away.
     */
    public function adjust(Item $item, int $quantity, string $reason, CarbonInterface|string $date, ?int $unitCost = null, string $kind = 'adjust', ?User $by = null): void
    {
        if (trim($reason) === '') {
            throw new BooksException(__('Say why the stock changed.'));
        }
        DB::transaction(function () use ($item, $quantity, $reason, $date, $unitCost, $kind, $by) {
            $move = $this->ledger->move($item, $quantity, $kind, $date, $quantity > 0 ? $unitCost : null, null, $reason, 'item', $item->getKey(), null, $by);
            $this->postDifference(Num::toInt((string) $move->value, Num::MONEY), $date, ($kind === 'waste' ? __('Waste') : __('Stock adjusted')).': '.$item->name.' ('.$reason.')', 'stock_move', $move->getKey(), $by);
        });
    }

    /** The stock-page moves that can be undone one by one (a count is undone as a whole). */
    public const UNDOABLE = ['opening', 'adjust', 'waste'];

    /** Whether an item's opening stock is in (and not undone). */
    public static function hasOpening(int $itemId): bool
    {
        return StockMove::query()->where('item_id', $itemId)->where('kind', 'opening')->where(fn ($q) => $q->whereNull('key')->orWhere('key', 'not like', 'undo:%'))
            ->get()->contains(fn (StockMove $move) => ! self::undone($move));
    }

    public static function undone(StockMove $move): bool
    {
        return StockMove::query()->where('key', 'undo:move:'.$move->getKey())->exists();
    }

    /**
     * Undo opening stock, an adjustment or waste: the opposite move at the exact value, and its entry
     * reversed (posted means fixed: never edited or deleted). Once only; not on a closed day.
     */
    public function undoMove(StockMove $move, ?User $by = null): void
    {
        // An undo is not undone itself (it carries the kind of what it undid): the change is entered again
        if (! in_array($move->kind, self::UNDOABLE, true) || str_starts_with((string) $move->key, 'undo:')) {
            throw new BooksException(__('Only opening stock, an adjustment or waste is undone here.'));
        }
        DB::transaction(function () use ($move, $by) {
            Item::query()->whereKey($move->item_id)->lockForUpdate()->first();
            if (self::undone($move)) {
                throw new BooksException(__('This has already been undone.'));
            }
            $this->reverse($move, 'undo:move:'.$move->getKey(), __('Undone: :reason', ['reason' => (string) ($move->reason ?? $move->kind)]), $by);
        });
    }

    /** Undo a posted count as a whole: every difference it posted is reversed. */
    public function undoCount(StockCount $count, ?User $by = null): void
    {
        DB::transaction(function () use ($count, $by) {
            $locked = StockCount::query()->whereKey($count->getKey())->lockForUpdate()->first();
            if ($locked === null || $locked->status !== 'posted') {
                throw new BooksException(__('Only a posted count can be undone.'));
            }
            foreach (StockMove::query()->where('source_type', 'stock_count')->where('source_id', $locked->getKey())->where('kind', 'count')->get() as $move) {
                $this->reverse($move, 'undo:move:'.$move->getKey(), __('Stock count undone'), $by, false);
            }
            if ($locked->entry_id !== null && ($entry = Entry::query()->find($locked->entry_id)) !== null) {
                $this->books->reverse($entry, __('Stock count undone'), $by);
            }
            $locked->forceFill(['status' => 'void'])->save();
        });
    }

    /**
     * The opposite of a move at its exact value. Taking stock back out at what it came in at could
     * leave value with no stock, or stock worth less than nothing, when some has gone out since at
     * another average: then it goes out at its share and the difference is a stock gain or loss. A move
     * that brought the item back from below zero has its value correction undone first (move and entry).
     */
    protected function reverse(StockMove $move, string $key, string $reason, ?User $by, bool $withEntries = true): void
    {
        $item = Item::query()->findOrFail($move->item_id);
        $quantity = Num::toInt((string) $move->quantity, Num::QUANTITY);
        $value = abs(Num::toInt((string) $move->value, Num::MONEY));
        $this->ledger->undoRevalue($move, $by);
        $back = $this->ledger->move($item, -$quantity, $move->kind, $move->date, null, $key, $reason, 'stock_move', $move->getKey(), \App\Business\Models\Location::query()->find($move->location_id), $by, $value);
        if ($withEntries) {
            foreach (Entry::query()->where('source_type', 'stock_move')->where('source_id', $move->getKey())->whereNull('reversed_by_id')->whereNull('reverses_id')->get() as $entry) {
                $this->books->reverse($entry, $reason, $by);
            }
        }
        $short = $quantity > 0 ? $value - abs(Num::toInt((string) $back->value, Num::MONEY)) : 0;
        if ($short !== 0) {
            $this->postDifference($short, $move->date, __('Stock difference on undoing'), 'stock_move', $back->getKey(), $by);
        }
    }

    /** Thrown away or spoiled: always out, always a loss. */
    public function waste(Item $item, int $quantity, string $reason, CarbonInterface|string $date, ?User $by = null): void
    {
        $this->adjust($item, -abs($quantity), $reason, $date, null, 'waste', $by);
    }

    /** A new count at a place: one line per item that keeps stock, with what the books say is there now. */
    public function startCount(CarbonInterface|string $date, ?Location $location = null, ?User $by = null): StockCount
    {
        $place = $location ?? $this->ledger->defaultLocation();

        return DB::transaction(function () use ($date, $place, $by) {
            $count = StockCount::query()->create(['location_id' => $place->getKey(), 'date' => Carbon::parse($date)->toDateString(), 'status' => 'draft', 'created_by' => $by?->getKey() ?? auth()->id()]);
            $levels = StockLevel::query()->where('location_id', $place->getKey())->pluck('quantity', 'item_id');
            Item::query()->active()->where('tracks_stock', true)->orderBy('name')->get()->each(fn (Item $item) => $count->lines()->create([
                'item_id' => $item->getKey(),
                'expected' => (string) ($levels[$item->getKey()] ?? '0'),
            ]));

            return $count;
        });
    }

    /**
     * Before the differences are shown: each line's "books say" becomes what the books say now, so the
     * review shows exactly what will be posted. Returns the items whose stock moved since the count was
     * started (a sale or a purchase during the count), for the seller to check.
     *
     * @return list<array{item: string, was: string, now: string}>
     */
    public function reviewCount(StockCount $count): array
    {
        return DB::transaction(function () use ($count) {
            $moved = [];
            foreach ($count->lines()->with('item')->get() as $line) {
                $now = Num::toInt((string) StockLevel::query()->where('item_id', $line->item_id)->where('location_id', $count->location_id)->value('quantity'), Num::QUANTITY);
                $was = Num::toInt((string) $line->expected, Num::QUANTITY);
                if ($now !== $was) {
                    $moved[] = ['item' => (string) $line->item?->label(), 'was' => Num::plain($was, Num::QUANTITY), 'now' => Num::plain($now, Num::QUANTITY)];
                    $line->forceFill(['expected' => Num::toDecimal($now, Num::QUANTITY)])->save();
                }
            }

            return $moved;
        });
    }

    /**
     * Post a count's differences, once, in one book entry: each counted item moves by what was counted
     * less what the books said at the review. If its stock moved since the review, nothing is posted and
     * the count is reviewed again, so what is posted is always what the seller saw. Items left empty stay.
     *
     * @return int how many items changed
     */
    public function postCount(StockCount $count, ?User $by = null): int
    {
        return DB::transaction(function () use ($count, $by) {
            $locked = StockCount::query()->whereKey($count->getKey())->lockForUpdate()->first();
            if ($locked === null || $locked->status !== 'draft') {
                throw new BooksException(__('This count has already been posted.'));
            }
            $gains = $losses = $changed = 0;
            $locked->lines()->whereNotNull('counted')->with('item')->get()->each(function (StockCountLine $line) use ($locked, $by, &$gains, &$losses, &$changed) {
                $here = Num::toInt((string) StockLevel::query()->where('item_id', $line->item_id)->where('location_id', $locked->location_id)->value('quantity'), Num::QUANTITY);
                if ($here !== Num::toInt((string) $line->expected, Num::QUANTITY)) {
                    throw new BooksException(__('The stock of :item changed since you reviewed the count. Review the differences again.', ['item' => (string) $line->item?->label()]));
                }
                $difference = Num::toInt((string) $line->counted, Num::QUANTITY) - $here;
                if ($difference === 0 || $line->item === null) {
                    return;
                }
                $move = $this->ledger->move($line->item, $difference, 'count', $locked->date, null, 'count:'.$locked->getKey().':'.$line->item_id, __('Stock count'), 'stock_count', $locked->getKey(), Location::query()->find($locked->location_id), $by);
                $value = Num::toInt((string) $move->value, Num::MONEY);
                $value > 0 ? $gains += $value : $losses -= $value;
                $changed++;
            });

            $lines = [];
            if ($gains > 0) {
                $lines[] = ['account' => 'stock', 'debit' => $gains];
                $lines[] = ['account' => 'stock_change', 'credit' => $gains];
            }
            if ($losses > 0) {
                $lines[] = ['account' => 'stock_change', 'debit' => $losses];
                $lines[] = ['account' => 'stock', 'credit' => $losses];
            }
            $entry = $lines === [] ? null : $this->books->post($locked->date, __('Stock count'), $lines, 'stock_count', $locked->getKey(), $by);
            $locked->forceFill(['status' => 'posted', 'posted_at' => now(), 'entry_id' => $entry?->getKey()])->save();

            return $changed;
        });
    }

    /** A stock move's value into the books: a gain (above zero) or a loss (below). Nothing for zero. */
    protected function postDifference(int $value, CarbonInterface|string $date, string $description, string $sourceType, int $sourceId, ?User $by): void
    {
        if ($value === 0) {
            return;
        }
        $lines = $value > 0
            ? [['account' => 'stock', 'debit' => $value], ['account' => 'stock_change', 'credit' => $value]]
            : [['account' => 'stock_change', 'debit' => -$value], ['account' => 'stock', 'credit' => -$value]];
        $this->books->post($date, $description, $lines, $sourceType, $sourceId, $by);
    }
}
