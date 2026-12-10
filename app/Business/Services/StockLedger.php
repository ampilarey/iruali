<?php

namespace App\Business\Services;

use App\Business\Jobs\SyncListingStock;
use App\Business\Models\Entry;
use App\Business\Models\Item;
use App\Business\Models\ItemListing;
use App\Business\Models\Location;
use App\Business\Models\Setting;
use App\Business\Models\StockLevel;
use App\Business\Models\StockMove;
use App\Business\Notifications\BusinessLowStock;
use App\Business\Support\BusinessContext;
use App\Business\Support\Num;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The only code that changes stock (docs/BUSINESS_TOOLS_BUILD.md → "One writer for stock"). Each move
 * locks the item and its level, refuses a key it has seen (the earlier move is returned and nothing
 * moves again), writes a biz_stock_moves row and updates the level and the item's totals.
 *
 * Cost is a moving average per item: stock coming in at a cost changes the average; stock going out
 * takes its share of the stock's value (all of it when the last unit goes, so nothing is left over
 * from rounding). Quantities are thousandths (integers), costs ten-thousandths, values laari.
 */
class StockLedger
{
    public function __construct(protected Books $books) {}

    /**
     * Move stock: $quantity above zero in, below zero out (thousandths of the item's unit). $unitCost
     * (ten-thousandths of MVR) for stock coming in at a known cost; without it, stock coming in takes
     * the item's average cost. Stock going out never takes a cost: it takes its share of the value.
     * $value (laari, above zero) gives the exact value instead: a purchase line coming in at what it
     * cost, or the same stock going back out when that purchase is voided. Going out, the exact value
     * is used only when it leaves the item sensible (no value without stock, none below zero);
     * otherwise the move takes its share at the average, and the caller books the difference between
     * the move's value and what it asked for.
     */
    public function move(
        Item $item,
        int $quantity,
        string $kind,
        CarbonInterface|string $date,
        ?int $unitCost = null,
        ?string $key = null,
        ?string $reason = null,
        ?string $sourceType = null,
        ?int $sourceId = null,
        ?Location $location = null,
        ?User $by = null,
        ?int $value = null,
    ): StockMove {
        if ($quantity === 0) {
            throw new BooksException('A stock move needs a quantity.');
        }
        if (($unitCost !== null && $unitCost < 0) || ($value !== null && $value < 0)) {
            throw new BooksException('A cost cannot be below zero.');
        }
        $day = Carbon::parse($date)->startOfDay();
        if ($key !== null && ($done = StockMove::query()->where('key', $key)->first()) !== null) {
            return $done; // already moved (a replayed job): once only, even on a closed day
        }
        if ($this->books->isClosed($day)) {
            throw new BooksException(__('The books are closed through :date: no stock can move on or before that day.', ['date' => (string) Setting::current()?->closed_through?->format('j M Y')]));
        }

        $move = DB::transaction(function () use ($item, $quantity, $kind, $day, $unitCost, $key, $reason, $sourceType, $sourceId, $location, $by, $value) {
            $exact = $value;
            $locked = Item::query()->whereKey($item->getKey())->lockForUpdate()->first();
            if ($locked === null) {
                throw new BooksException('That item is not one of this shop\'s.');
            }
            if ($key !== null && ($done = StockMove::query()->where('key', $key)->first()) !== null) {
                return $done; // already moved: once only
            }
            if (! $locked->tracks_stock) {
                throw new BooksException(__(':item does not keep stock.', ['item' => $locked->name]));
            }
            $place = $location ?? $this->defaultLocation();
            if (Location::query()->whereKey($place->getKey())->doesntExist()) {
                throw new BooksException('That place is not one of this shop\'s.');
            }
            $level = StockLevel::query()->firstOrCreate(['item_id' => $locked->getKey(), 'location_id' => $place->getKey()]);
            $level = StockLevel::query()->whereKey($level->getKey())->lockForUpdate()->firstOrFail();

            $totalQty = Num::toInt((string) $locked->stock_qty, Num::QUANTITY);
            $totalValue = Num::toInt((string) $locked->stock_value, Num::MONEY);
            $average = Num::toInt((string) $locked->avg_cost, Num::COST);
            $here = Num::toInt((string) $level->quantity, Num::QUANTITY);

            if ($quantity > 0 && $exact !== null) {
                // What a purchase line cost, to the laari: the stock and the debt agree exactly
                $value = $exact;
                $cost = Num::divideRounded($value * 100000, $quantity);
            } elseif ($quantity > 0) {
                $cost = $unitCost ?? $average;
                $value = self::value($quantity, $cost);
            } else {
                $out = -$quantity;
                if ($here - $out < 0 && ! (bool) Setting::current()?->allow_negative_stock) {
                    throw new BooksException(__('Not enough :item in stock: :have :unit there, :want :unit asked for.', [
                        'item' => $locked->name, 'have' => Num::plain($here, Num::QUANTITY), 'want' => Num::plain($out, Num::QUANTITY), 'unit' => $locked->unit,
                    ]));
                }
                // Its share of what the stock cost (or, given, what it came in at); the last of it takes all that is left
                $share = match (true) {
                    $totalQty > 0 && $out >= $totalQty => -$totalValue - ($out > $totalQty ? self::value($out - $totalQty, $average) : 0),
                    $totalQty > 0 => -Num::divideRounded($totalValue * $out, $totalQty),
                    default => -self::value($out, $average),
                };
                // Back out at what it came in at, unless that would leave value with no stock, or stock
                // worth less than nothing (some went out at another average since): then its share, and
                // the caller books the difference as a stock gain or loss (DocService::void)
                $leaves = $totalQty - $out;
                $value = $exact !== null && ! ($leaves === 0 && $totalValue !== $exact) && ! ($leaves > 0 && $totalValue < $exact)
                    ? -$exact
                    : $share;
                $cost = Num::divideRounded(abs($value) * 100000, $out);
            }

            $newQty = $totalQty + $quantity;
            $newValue = $totalValue + $value;
            // Below zero allowed: stock coming back from below zero fills the gap at what came in, so the
            // item is never left with value but no stock or worth less than nothing; what the gap had
            // been valued at differs, and that difference is a stock gain or loss (a 'revalue' move)
            $revalue = 0;
            if ($quantity > 0 && $totalQty < 0) {
                $revalue = self::value($newQty, $cost) - $newValue;
                $newValue += $revalue;
            }
            $newAverage = match (true) {
                $newQty > 0 => Num::divideRounded($newValue * 100000, $newQty),
                $quantity > 0 => $cost,
                // Undoing stock that came in (a void or an undo: out at an exact value) and leaving none: the
                // cost goes back to the item's latest receipt still standing, not the one just undone
                $newQty === 0 && $exact !== null && $key !== null => $this->standingCost($locked, $key),
                default => $average,
            };
            $locked->forceFill([
                'stock_qty' => Num::toDecimal($newQty, Num::QUANTITY),
                'stock_value' => Num::toDecimal($newValue, Num::MONEY),
                'avg_cost' => Num::toDecimal($newAverage, Num::COST),
            ])->save();
            $level->forceFill(['quantity' => Num::toDecimal($here + $quantity, Num::QUANTITY)])->save();

            $made = StockMove::query()->create([
                'item_id' => $locked->getKey(),
                'location_id' => $place->getKey(),
                'date' => $day->toDateString(),
                'kind' => $kind,
                'quantity' => Num::toDecimal($quantity, Num::QUANTITY),
                'unit_cost' => Num::toDecimal($cost, Num::COST),
                'value' => Num::toDecimal($value, Num::MONEY),
                'balance_after' => Num::toDecimal($here + $quantity, Num::QUANTITY),
                'reason' => $reason !== null ? mb_substr($reason, 0, 255) : null,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'key' => $key,
                'created_by' => $by?->getKey() ?? auth()->id(),
            ]);
            if ($revalue !== 0) {
                $this->revalue($made, $revalue, $by);
            }

            return $made;
        });

        $shop = BusinessContext::requireShopId();
        DB::afterCommit(fn () => BusinessContext::for($shop, fn () => $this->lowStockAlert($item)));
        // A linked listing follows the item (part 10), only while the stock feature is on (read-only or off,
        // orders no longer follow the item, so the listing is the shop's); a failure there never undoes the move
        if (ItemListing::query()->where('item_id', $item->getKey())->exists() && \App\Business\Billing\BusinessAccess::on(User::query()->find($shop), 'stock')) {
            try {
                SyncListingStock::dispatch($shop, (int) $item->getKey())->afterCommit();
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $move;
    }

    /**
     * The unit cost of the item's latest stock that came in and has not been undone (ten-thousandths;
     * 0 when there is none), while $undoing (the key of the move being made) undoes another. An undo's
     * key names what it undoes: "void:{the original's key}" for a document, batch or trip line,
     * "undo:move:{id}" for a single move or a count's.
     */
    protected function standingCost(Item $item, string $undoing): int
    {
        $undoKeys = StockMove::query()->where('item_id', $item->getKey())->where(fn ($q) => $q->where('key', 'like', 'void:%')->orWhere('key', 'like', 'undo:%'))
            ->pluck('key')->push($undoing)->filter()->map(fn ($key) => (string) $key);
        $undoneKeys = $undoKeys->filter(fn (string $key) => str_starts_with($key, 'void:'))->map(fn (string $key) => substr($key, 5))->all();
        $undoneIds = $undoKeys->filter(fn (string $key) => str_starts_with($key, 'undo:move:'))->map(fn (string $key) => (int) substr($key, 10))->all();
        $in = StockMove::query()->where('item_id', $item->getKey())->where('quantity', '>', 0)->where('kind', '!=', 'revalue')
            ->where(fn ($q) => $q->whereNull('key')->orWhere(fn ($q) => $q->where('key', 'not like', 'void:%')->where('key', 'not like', 'undo:%')))
            ->orderByDesc('date')->orderByDesc('id')->get(['id', 'key', 'unit_cost']);
        foreach ($in as $move) {
            if (! in_array((int) $move->getKey(), $undoneIds, true) && ($move->key === null || ! in_array($move->key, $undoneKeys, true))) {
                return Num::toInt((string) $move->unit_cost, Num::COST);
            }
        }

        return 0;
    }

    /**
     * A value-only move (no quantity) after stock came back from below zero, and its book entry. The move
     * names the move that came in (its source); the entry names the 'revalue' move itself, so undoing the
     * move that came in reverses its own entry and undoRevalue() this one, each with its own move.
     */
    protected function revalue(StockMove $move, int $laari, ?User $by): void
    {
        $revalued = StockMove::query()->create([
            'item_id' => $move->item_id, 'location_id' => $move->location_id, 'date' => $move->date, 'kind' => 'revalue',
            'quantity' => '0.000', 'unit_cost' => '0.0000', 'value' => Num::toDecimal($laari, Num::MONEY), 'balance_after' => $move->balance_after,
            'reason' => __('Value corrected after stock below zero'), 'source_type' => 'stock_move', 'source_id' => $move->getKey(), 'created_by' => $by?->getKey() ?? auth()->id(),
        ]);
        $this->books->post($move->date, __('Value corrected after stock below zero'), $laari > 0
            ? [['account' => 'stock', 'debit' => $laari], ['account' => 'stock_change', 'credit' => $laari]]
            : [['account' => 'stock_change', 'debit' => -$laari], ['account' => 'stock', 'credit' => -$laari]], 'stock_move', $revalued->getKey(), $by);
    }

    /**
     * Before stock that came in is taken back out (a void or an undo): when its move brought the item
     * back from below zero, the value correction it made (its 'revalue' move) is undone first, by the
     * opposite value-only move and its entry reversed. Taking the stock out then finds the value it came
     * in at, so with nothing moved since the item is back exactly as it was. Nothing when the move made
     * no correction, or it is undone already, or a later correction still stands: that one valued all
     * the item's stock at its own cost, so this one no longer counts in the value and undoing it would
     * count it twice (the stock then goes out at its share and the caller books the difference).
     * Refused when so much has moved since that the stock left would be worth less than nothing (a
     * correction that was a gain larger than all the stock is now).
     */
    public function undoRevalue(StockMove $move, ?User $by = null): void
    {
        $revalue = StockMove::query()->where('kind', 'revalue')->where('source_type', 'stock_move')->where('source_id', $move->getKey())->first();
        if ($revalue === null) {
            return;
        }
        DB::transaction(function () use ($move, $revalue, $by) {
            $locked = Item::query()->whereKey($move->item_id)->lockForUpdate()->first();
            $key = 'undo:move:'.$revalue->getKey();
            if ($locked === null || StockMove::query()->where('key', $key)->exists()) {
                return;
            }
            // A later correction not undone since replaced this one: it stays (corrections have no key; their undos do)
            $later = StockMove::query()->where('item_id', $locked->getKey())->where('kind', 'revalue')->whereNull('key')->where('id', '>', $revalue->getKey())->pluck('id');
            if (StockMove::query()->whereIn('key', $later->map(fn ($id) => 'undo:move:'.$id)->all())->count() < $later->count()) {
                return;
            }
            if ($this->books->isClosed($revalue->date)) {
                throw new BooksException(__('The books are closed through :date: no stock can move on or before that day.', ['date' => (string) Setting::current()?->closed_through?->format('j M Y')]));
            }
            $laari = -Num::toInt((string) $revalue->value, Num::MONEY);
            $totalValue = Num::toInt((string) $locked->stock_value, Num::MONEY) + $laari;
            // The stock about to go out leaves some (or none) behind: that must not be worth less than nothing
            if (Num::toInt((string) $locked->stock_qty, Num::QUANTITY) - Num::toInt((string) $move->quantity, Num::QUANTITY) >= 0 && $totalValue < 0) {
                throw new BooksException(__('Too much of :item has come and gone since, so this cannot be undone. Count its stock instead.', ['item' => $locked->name]));
            }
            $here = StockLevel::query()->where('item_id', $locked->getKey())->where('location_id', $revalue->location_id)->lockForUpdate()->value('quantity');
            // Only the value changes: the average stays until the stock goes out
            $locked->forceFill(['stock_value' => Num::toDecimal($totalValue, Num::MONEY)])->save();
            StockMove::query()->create([
                'item_id' => $locked->getKey(), 'location_id' => $revalue->location_id, 'date' => $revalue->date, 'kind' => 'revalue',
                'quantity' => '0.000', 'unit_cost' => '0.0000', 'value' => Num::toDecimal($laari, Num::MONEY), 'balance_after' => (string) ($here ?? '0.000'),
                'reason' => __('Undone: :reason', ['reason' => __('Value corrected after stock below zero')]), 'source_type' => 'stock_move', 'source_id' => $revalue->getKey(),
                'key' => $key, 'created_by' => $by?->getKey() ?? auth()->id(),
            ]);
            foreach (Entry::query()->where('source_type', 'stock_move')->where('source_id', $revalue->getKey())->whereNull('reversed_by_id')->whereNull('reverses_id')->get() as $entry) {
                $this->books->reverse($entry, null, $by);
            }
        });
    }

    /** What a quantity costs at a unit cost: thousandths × ten-thousandths → laari. */
    public static function value(int $quantity, int $unitCost): int
    {
        $value = Num::divideRounded(Num::multiply($quantity, $unitCost), 100000);
        if (abs($value) > Num::MAX_MONEY) {
            throw new BooksException(__('That number is too large.'));
        }

        return $value;
    }

    /** The shop's place for stock: its first one, made ("Main store") when it has none. */
    public function defaultLocation(): Location
    {
        $settings = Setting::current();
        $place = $settings?->default_location_id ? Location::query()->find($settings->default_location_id) : null;
        $place ??= Location::query()->where('archived', false)->orderBy('id')->first();
        if ($place === null) {
            // Two first moves at once: the settings row is the lock, and the second finds the first's place
            $lock = Setting::query()->lockForUpdate()->first();
            $place = Location::query()->where('archived', false)->orderBy('id')->first() ?? Location::query()->create(['name' => 'Main store']);
            $settings = $lock ?? $settings;
        }
        if ($settings !== null && $settings->default_location_id !== $place->getKey()) {
            $settings->forceFill(['default_location_id' => $place->getKey()])->save();
        }

        return $place;
    }

    /** The low-stock alert, once per item until it is back above its level. Never stops a move. */
    protected function lowStockAlert(Item $item): void
    {
        try {
            $fresh = Item::query()->find($item->getKey());
            if ($fresh === null) {
                return;
            }
            if ($fresh->isLow() && $fresh->low_alerted_at === null) {
                // Claimed in one statement: two moves committing together send it once
                if (Item::query()->whereKey($fresh->getKey())->whereNull('low_alerted_at')->update(['low_alerted_at' => now()]) === 1) {
                    User::query()->find(BusinessContext::requireShopId())?->notify(new BusinessLowStock($fresh));
                }
            } elseif (! $fresh->isLow() && $fresh->low_alerted_at !== null) {
                $fresh->forceFill(['low_alerted_at' => null])->save();
            }
        } catch (Throwable $e) {
            report($e);
        }
    }
}
