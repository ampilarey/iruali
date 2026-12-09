<?php

namespace App\Business\Services;

use App\Business\Billing\BusinessAccess;
use App\Business\Models\Account;
use App\Business\Models\Asset;
use App\Business\Models\Doc;
use App\Business\Models\Entry;
use App\Business\Models\Expense;
use App\Business\Models\Item;
use App\Business\Models\Party;
use App\Business\Models\Setting;
use App\Business\Models\StockMove;
use App\Business\Models\Trip;
use App\Business\Models\TripMember;
use App\Business\Models\TripOutput;
use App\Business\Support\BusinessContext;
use App\Business\Support\Num;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Trips and shares (docs/BUSINESS_TOOLS_BUILD.md, part 8). What came back is income: into the shop's
 * own stock at this trip's price (booked as trip income), or sold to someone (an invoice). Its
 * expenses are part 6's expenses with the trip set. Settling: income less expenses (and a loss
 * carried in) is the profit; the owner's cut, only if one is set, comes off first; the rest is divided
 * by share units, the rounding left over going to the asset. Workers' shares are owed to them; the
 * asset's share stays the owner's profit. A loss is carried by the owner (the default) or into the
 * asset's next trip.
 *
 * While a trip is open a wrong line is removed (voided: its stock move and income reversed, or its
 * invoice voided) and a wrong expense undone. Once settled a trip is fixed: its figures are the ones
 * stored at settlement, and only the owner can undo the settlement (the shares entry is reversed), as
 * long as no share it booked has been paid. Every change locks the trip's row, as settling does.
 */
class TripService
{
    public const LOSS_RULES = ['owner', 'carry'];

    public function __construct(protected Books $books, protected StockLedger $ledger, protected DocService $docs, protected MoneyService $money) {}

    /**
     * A new trip for an asset, with its members' units from the asset's usual plan (changeable until it
     * is settled), and a loss carried in from the asset's last trip if that one passed it on.
     *
     * @param  array<int, string>  $workers  party id => role (captain, crew...)
     */
    public function start(Asset $asset, string $name, CarbonInterface|string $date, array $workers = [], ?string $lossRule = null, ?float $ownerCutPct = null, ?User $by = null): Trip
    {
        if (Asset::query()->whereKey($asset->getKey())->doesntExist()) {
            throw new BooksException('That asset is not one of this shop\'s.');
        }

        return DB::transaction(function () use ($asset, $name, $date, $workers, $lossRule, $ownerCutPct, $by) {
            // The asset first: two trips started for it at once never both take the loss it carries
            Asset::query()->whereKey($asset->getKey())->lockForUpdate()->first();
            $trip = Trip::query()->create([
                'asset_id' => $asset->getKey(),
                'name' => mb_substr(trim($name), 0, 100),
                'started_on' => Carbon::parse($date)->toDateString(),
                'loss_rule' => in_array($lossRule, self::LOSS_RULES, true) ? $lossRule : (Setting::current()?->loss_rule ?: 'owner'),
                'owner_cut_pct' => self::cut($ownerCutPct),
                'created_by' => $by?->getKey() ?? auth()->id(),
            ]);
            // A loss the asset's last settled trip passed on, not yet taken by another trip (a void one gave it back)
            $last = Trip::query()->where('asset_id', $asset->getKey())->where('status', 'settled')->where('carry_out', '>', 0)
                ->whereNotIn('id', Trip::query()->whereNotNull('carried_from_id')->where('status', '!=', 'void')->select('carried_from_id'))
                ->latest('settled_at')->first();
            if ($last !== null) {
                $trip->forceFill(['carried_in' => $last->carry_out, 'carried_from_id' => $last->getKey()])->save();
            }
            $trip->members()->create(['party_id' => null, 'role' => 'asset', 'units' => self::units($asset->unitsFor('asset'))]);
            foreach ($workers as $partyId => $role) {
                $this->setMember($trip, Party::query()->findOrFail($partyId), $role, null);
            }

            return $trip->refresh();
        });
    }

    /** Add a worker, or change their role and units (from the asset's plan when not given). */
    public function setMember(Trip $trip, Party $party, string $role, ?string $units): TripMember
    {
        return DB::transaction(function () use ($trip, $party, $role, $units) {
            $this->mustBeOpen($trip);
            $role = mb_substr(trim($role) ?: 'crew', 0, 30);
            $member = TripMember::query()->firstOrNew(['trip_id' => $trip->getKey(), 'party_id' => $party->getKey()]);
            $member->fill(['role' => $role, 'units' => self::units($units ?? $trip->asset?->unitsFor($role) ?? '1')])->save();

            return $member;
        });
    }

    /** Change the asset's own units for this trip. */
    public function setAssetUnits(Trip $trip, string $units): void
    {
        DB::transaction(function () use ($trip, $units) {
            $this->mustBeOpen($trip);
            TripMember::query()->where('trip_id', $trip->getKey())->whereNull('party_id')->update(['units' => self::units($units)]);
        });
    }

    public function removeMember(Trip $trip, TripMember $member): void
    {
        DB::transaction(function () use ($trip, $member) {
            $this->mustBeOpen($trip);
            if ((int) $member->trip_id !== (int) $trip->getKey()) {
                throw new BooksException(__('That person is not on this :trip.', ['trip' => $this->word()]));
            }
            if ($member->party_id === null) {
                throw new BooksException(__('The asset always takes part; set its units to zero instead.'));
            }
            $member->delete();
        });
    }

    /** While a trip is open: whether its owner carries a loss or it goes into the next trip, and the owner's cut. */
    public function setTerms(Trip $trip, string $lossRule, ?float $ownerCutPct): void
    {
        if (! in_array($lossRule, self::LOSS_RULES, true)) {
            throw new BooksException(__('Pick what happens to a loss.'));
        }
        DB::transaction(function () use ($trip, $lossRule, $ownerCutPct) {
            $this->mustBeOpen($trip);
            Trip::query()->whereKey($trip->getKey())->firstOrFail()->fill(['loss_rule' => $lossRule, 'owner_cut_pct' => self::cut($ownerCutPct)])->save();
        });
    }

    /**
     * An expense for the trip: part 6's expense with the trip set. Trip expenses are part of trips, so
     * they are taken (and undone) whatever the state of the `money` feature.
     */
    public function expense(Trip $trip, Account $category, int $amount, CarbonInterface|string $date, ?Account $paidFrom, ?Party $party = null, ?string $note = null, ?User $by = null): Expense
    {
        // Not paid from an account, it would be owed to the person: a purchase, paid only under Buying (as on the Money page)
        if ($paidFrom === null && ! BusinessAccess::on(User::query()->find(BusinessContext::requireShopId()), 'buying')) {
            throw new BooksException(__('Pick the cash or bank account it was paid from.'));
        }

        return DB::transaction(function () use ($trip, $category, $amount, $date, $paidFrom, $party, $note, $by) {
            $this->mustBeOpen($trip);

            return $this->money->expense($category, $amount, $date, $paidFrom, $party, false, $note, null, $trip->getKey(), $by);
        });
    }

    /** Undo a trip's expense while the trip is open (MoneyService refuses it once the trip is settled). */
    public function undoExpense(Trip $trip, Expense $expense, ?User $by = null): void
    {
        if ((int) $expense->trip_id !== (int) $trip->getKey()) {
            throw new BooksException(__('That expense is not one of this :trip\'s.', ['trip' => $this->word()]));
        }
        $this->money->voidExpense($expense, $by);
    }

    /**
     * What came back: $quantity (thousandths) at $price (laari each, this trip's price), into the
     * shop's own stock (received at that price, booked as trip income) or sold to $buyer (an invoice).
     */
    public function output(Trip $trip, ?Item $item, string $description, int $quantity, int $price, string $destination, ?Party $buyer = null, ?User $by = null): TripOutput
    {
        $this->mustBeOpen($trip, false); // a quick answer; checked again under the lock as it is written
        if ($quantity <= 0 || $price < 0) {
            throw new BooksException(__('Each line needs a quantity above zero and a price.'));
        }
        $item = $item !== null ? Item::query()->find($item->getKey()) : null; // read again, through the shop's scope
        $sold = $destination === 'sold';
        if (! $sold && ($item === null || ! $item->tracks_stock)) {
            throw new BooksException(__('Pick a stock item to take it into your stock.'));
        }
        if ($sold && ! $this->canSell()) {
            throw new BooksException(__('Selling on invoice is not on for your shop: take it into your stock instead.'));
        }
        if ($sold && $buyer === null) {
            throw new BooksException(__('Pick who bought it.'));
        }
        $total = Num::lineTotal($price, $quantity);
        $label = trim($description) ?: (string) $item?->name;
        $line = fn () => TripOutput::query()->create([
            'trip_id' => $trip->getKey(), 'item_id' => $item?->getKey(), 'description' => mb_substr($label, 0, 200),
            'quantity' => Num::toDecimal($quantity, Num::QUANTITY), 'price' => Num::toDecimal($price, Num::MONEY), 'total' => Num::toDecimal($total, Num::MONEY),
            'destination' => $sold ? 'sold' : 'stock', 'party_id' => $buyer?->getKey(),
        ]);

        if ($sold && $buyer !== null) {
            // Sold straight from the trip: an invoice line in words (it never was in the shop's stock), with
            // GST as the item has it. Not inside a transaction of ours: a registered shop's invoice takes its
            // tax number first in its own (GstService::withShopInvoiceNumber); the line is written in it.
            $output = null;
            $this->docs->sale($buyer, today(), [['description' => $label.' ('.$trip->name.')', 'quantity' => $quantity, 'unit_price' => $price, 'gst' => $item->gst_applies ?? true]], null, null, null, true, $by,
                function (Doc $doc) use ($trip, $line, &$output) {
                    $this->mustBeOpen($trip);
                    $output = $line();
                    $output->forceFill(['doc_id' => $doc->getKey(), 'entry_id' => $doc->entry_id])->save();
                });

            return $output ?? throw new BooksException(__('The sale was not saved.'));
        }

        return DB::transaction(function () use ($trip, $item, $label, $quantity, $total, $by, $line) {
            $this->mustBeOpen($trip);
            $output = $line();
            if ($item !== null) {
                $move = $this->ledger->move($item, $quantity, 'trip', today(), null, 'trip:'.$output->getKey(), $trip->name, 'trip', $trip->getKey(), null, $by, $total);
                $entry = $total > 0 ? $this->books->post(today(), __(':output from :trip', ['output' => $label, 'trip' => $trip->name]), [
                    ['account' => 'stock', 'debit' => $total], ['account' => 'trip_income', 'credit' => $total],
                ], 'trip', $trip->getKey(), $by) : null;
                $output->forceFill(['stock_move_id' => $move->getKey(), 'entry_id' => $entry?->getKey()])->save();
            }

            return $output;
        });
    }

    /**
     * Remove a wrong line while the trip is open: taken into stock, the stock goes back out at what it
     * came in at and the trip income is reversed; sold, its invoice is voided. The line is kept, marked.
     * Fish sold since at a mixed average can leave too little value for that: the stock goes out at its
     * share and the difference is a stock gain or loss (also for a line priced at nothing).
     */
    public function voidOutput(Trip $trip, TripOutput $output, ?User $by = null): void
    {
        DB::transaction(function () use ($trip, $output, $by) {
            $this->mustBeOpen($trip);
            $locked = TripOutput::query()->where('trip_id', $trip->getKey())->whereKey($output->getKey())->lockForUpdate()->first();
            if ($locked === null || $locked->voided_at !== null) {
                throw new BooksException(__('This line has already been removed.'));
            }
            $reason = __('Removed from :trip', ['trip' => $trip->name]);
            if ($locked->doc_id !== null) {
                $doc = Doc::query()->find($locked->doc_id);
                if ($doc !== null && $doc->status !== 'void') {
                    $this->docs->void($doc, $reason, $by, bySource: true);
                }
            } else {
                $move = $locked->stock_move_id !== null ? StockMove::query()->find($locked->stock_move_id) : null;
                $item = $locked->item_id !== null ? Item::query()->find($locked->item_id) : null;
                if ($move !== null && $item !== null) {
                    if ($this->books->isClosed($move->date)) {
                        throw new BooksException(__('The books are closed for that day: it cannot be removed.'));
                    }
                    $value = Num::toInt((string) $move->value, Num::MONEY);
                    $this->ledger->undoRevalue($move, $by);
                    $back = $this->ledger->move($item, -Num::toInt((string) $move->quantity, Num::QUANTITY), 'trip', $move->date, null, 'void:trip:'.$locked->getKey(), $reason, 'trip', $trip->getKey(), null, $by, $value);
                    $difference = $value + Num::toInt((string) $back->value, Num::MONEY);
                    if ($difference !== 0) {
                        $this->books->post($move->date, __('Stock difference on undoing'), $difference > 0
                            ? [['account' => 'stock', 'debit' => $difference], ['account' => 'stock_change', 'credit' => $difference]]
                            : [['account' => 'stock_change', 'debit' => -$difference], ['account' => 'stock', 'credit' => -$difference]], 'trip', $trip->getKey(), $by);
                    }
                }
                if ($locked->entry_id !== null && ($entry = Entry::query()->find($locked->entry_id)) !== null) {
                    $this->books->reverse($entry, $reason, $by);
                }
            }
            $locked->forceFill(['voided_at' => now()])->save();
        });
    }

    /** Void an open trip started by mistake: only while nothing is posted on it (no line, no expense left). */
    public function void(Trip $trip): void
    {
        DB::transaction(function () use ($trip) {
            $this->mustBeOpen($trip);
            if (TripOutput::query()->where('trip_id', $trip->getKey())->counted()->exists() || Expense::query()->where('trip_id', $trip->getKey())->whereNull('voided_at')->exists()) {
                throw new BooksException(__('Remove its lines and undo its expenses first.'));
            }
            Trip::query()->whereKey($trip->getKey())->firstOrFail()->forceFill(['status' => 'void'])->save();
        });
    }

    /**
     * Every figure of the settlement, amounts in laari: for an open trip as it would settle now; for a
     * settled one, what was stored (and booked) when it was settled.
     *
     * @return array{income: int, expenses: int, carried_in: int, profit: int, owner_cut: int, to_share: int, shares: array<int, int>, carry_out: int, units: array<int, string>}
     */
    public function figures(Trip $trip): array
    {
        $row = Trip::query()->find($trip->getKey()) ?? $trip;

        return $row->status === 'settled' ? $this->stored($row) : $this->compute($row);
    }

    /**
     * A check of every figure: settling refuses when the figures are not the ones the owner was shown.
     *
     * @param  array<string, mixed>  $figures
     */
    public static function fingerprint(array $figures): string
    {
        return hash('sha256', (string) json_encode($figures));
    }

    /**
     * Settle the trip: workers' shares are booked as owed to them; then the trip is fixed. $expect, the
     * fingerprint() of the figures shown, refuses figures that changed since.
     */
    public function settle(Trip $trip, ?User $by = null, ?string $expect = null): Trip
    {
        return DB::transaction(function () use ($trip, $by, $expect) {
            $locked = Trip::query()->whereKey($trip->getKey())->lockForUpdate()->first();
            if ($locked === null || ! $locked->isOpen()) {
                throw new BooksException($locked?->status === 'void' ? __('This :trip is void: it cannot be changed.', ['trip' => $this->word()]) : __('This :trip is already settled.', ['trip' => $this->word()]));
            }
            $figures = $this->compute($locked);
            if ($expect !== null && ! hash_equals(self::fingerprint($figures), $expect)) {
                throw new BooksException(__('The figures changed since the page was opened. Check them and settle again.'));
            }
            $lines = [];
            foreach ($locked->members()->with('party')->get() as $member) {
                $amount = $figures['shares'][$member->getKey()] ?? 0;
                $member->forceFill(['amount' => Num::toDecimal($amount, Num::MONEY)])->save();
                if ($member->party !== null && $amount > 0) {
                    $lines[] = ['account' => 'shares_owed', 'party' => $member->party, 'credit' => $amount, 'memo' => __('Share of :trip', ['trip' => $locked->name])];
                }
            }
            $workers = array_sum(array_column($lines, 'credit'));
            $entry = null;
            if ($workers > 0) {
                array_unshift($lines, ['account' => 'shares', 'debit' => $workers]);
                $entry = $this->books->post(today(), __('Shares of :trip', ['trip' => $locked->name]), $lines, 'trip', $locked->getKey(), $by);
            }
            $locked->forceFill([
                'status' => 'settled', 'settled_at' => now(), 'ended_on' => $locked->ended_on ?? today()->toDateString(),
                'income' => Num::toDecimal($figures['income'], Num::MONEY), 'expenses' => Num::toDecimal($figures['expenses'], Num::MONEY),
                'profit' => Num::toDecimal($figures['profit'], Num::MONEY), 'owner_cut' => Num::toDecimal($figures['owner_cut'], Num::MONEY),
                'carry_out' => Num::toDecimal($figures['carry_out'], Num::MONEY), 'entry_id' => $entry?->getKey(),
            ])->save();

            return $locked;
        });
    }

    /**
     * Undo a settlement that was wrong (the owner's): the shares entry is reversed and the trip is open
     * again. Refused when a share it booked has been paid (undo those payments first: no one's shares
     * owed goes below zero), or when the next trip has already taken the loss it carried out.
     */
    public function unsettle(Trip $trip, ?User $by = null): Trip
    {
        return DB::transaction(function () use ($trip, $by) {
            $locked = Trip::query()->whereKey($trip->getKey())->lockForUpdate()->first();
            if ($locked === null || $locked->status !== 'settled') {
                throw new BooksException(__('This :trip is not settled.', ['trip' => $this->word()]));
            }
            $next = Trip::query()->where('carried_from_id', $locked->getKey())->where('status', '!=', 'void')->first();
            if ($next !== null) {
                throw new BooksException(__('Its loss is already carried into :next, so its settlement stays.', ['next' => $next->name]));
            }
            foreach ($locked->members()->with('party')->get() as $member) {
                $amount = Num::toInt((string) ($member->amount ?? '0'), Num::MONEY);
                if ($member->party !== null && $amount > 0 && $this->sharesOwed($member->party) < $amount) {
                    throw new BooksException(__(':name has been paid shares this would take back. Undo those payments first.', ['name' => $member->party->name]));
                }
            }
            if ($locked->entry_id !== null && ($entry = Entry::query()->find($locked->entry_id)) !== null) {
                $this->books->reverse($entry, __('Settlement of :trip undone', ['trip' => $locked->name]), $by);
            }
            TripMember::query()->where('trip_id', $locked->getKey())->update(['amount' => null]);
            $locked->forceFill([
                'status' => 'open', 'settled_at' => null, 'ended_on' => null, 'income' => null, 'expenses' => null, 'profit' => null,
                'owner_cut' => null, 'carry_out' => '0.00', 'entry_id' => null,
            ])->save();

            return $locked;
        });
    }

    /** What a worker is owed in shares (all trips, less what has been paid), in laari. */
    public function sharesOwed(Party $worker): int
    {
        return -$this->books->partyBalanceIn('shares_owed', $worker);
    }

    /** A catch is sold on invoice only while the shop's Selling feature is on (not off, not read-only). */
    public function canSell(): bool
    {
        return BusinessAccess::on(User::query()->find(BusinessContext::requireShopId()), 'selling');
    }

    /**
     * The settlement as it would be now, from the lines that count, the expenses not undone and the
     * members' units.
     *
     * @return array{income: int, expenses: int, carried_in: int, profit: int, owner_cut: int, to_share: int, shares: array<int, int>, carry_out: int, units: array<int, string>}
     */
    protected function compute(Trip $trip): array
    {
        $income = (int) $trip->countedOutputs()->get()->sum(fn (TripOutput $o) => Num::toInt((string) $o->total, Num::MONEY));
        $expenses = (int) Expense::query()->where('trip_id', $trip->getKey())->whereNull('voided_at')->get()->sum(fn (Expense $e) => Num::toInt((string) $e->amount, Num::MONEY));
        $carried = Num::toInt((string) $trip->carried_in, Num::MONEY);
        $profit = $income - $expenses - $carried;
        $members = $trip->members()->get();
        $shares = $members->mapWithKeys(fn (TripMember $m) => [$m->getKey() => 0])->all();
        $units = $members->mapWithKeys(fn (TripMember $m) => [$m->getKey() => (string) $m->units])->all();
        $cut = $toShare = $carryOut = 0;

        if ($profit > 0) {
            $cut = $trip->owner_cut_pct !== null ? Num::divideRounded($profit * Num::toInt((string) $trip->owner_cut_pct, Num::MONEY), 10000) : 0;
            $toShare = $profit - $cut;
            // Units to thousandths, as whole numbers; workers' shares rounded down, the asset takes what is left
            $weights = $members->mapWithKeys(fn (TripMember $m) => [$m->getKey() => Num::toInt((string) $m->units, Num::QUANTITY)])->all();
            $sum = array_sum($weights);
            $asset = $members->first(fn (TripMember $m) => $m->party_id === null);
            if ($sum > 0) {
                foreach ($members as $member) {
                    if ($member->party_id !== null) {
                        $shares[$member->getKey()] = intdiv($toShare * $weights[$member->getKey()], $sum);
                    }
                }
                if ($asset !== null) {
                    $shares[$asset->getKey()] = $toShare - array_sum($shares);
                }
            } elseif ($asset !== null) {
                $shares[$asset->getKey()] = $toShare;
            }
        } elseif ($profit < 0 && $trip->loss_rule === 'carry') {
            $carryOut = -$profit;
        }

        return ['income' => $income, 'expenses' => $expenses, 'carried_in' => $carried, 'profit' => $profit, 'owner_cut' => $cut, 'to_share' => $toShare, 'shares' => $shares, 'carry_out' => $carryOut, 'units' => $units];
    }

    /**
     * A settled trip's figures as they were stored, and booked, when it was settled.
     *
     * @return array{income: int, expenses: int, carried_in: int, profit: int, owner_cut: int, to_share: int, shares: array<int, int>, carry_out: int, units: array<int, string>}
     */
    protected function stored(Trip $trip): array
    {
        $members = $trip->members()->get();
        $profit = Num::toInt((string) $trip->profit, Num::MONEY);
        $cut = Num::toInt((string) $trip->owner_cut, Num::MONEY);

        return [
            'income' => Num::toInt((string) $trip->income, Num::MONEY), 'expenses' => Num::toInt((string) $trip->expenses, Num::MONEY),
            'carried_in' => Num::toInt((string) $trip->carried_in, Num::MONEY), 'profit' => $profit, 'owner_cut' => $cut,
            'to_share' => $profit > 0 ? $profit - $cut : 0,
            'shares' => $members->mapWithKeys(fn (TripMember $m) => [$m->getKey() => Num::toInt((string) $m->amount, Num::MONEY)])->all(),
            'carry_out' => Num::toInt((string) $trip->carry_out, Num::MONEY),
            'units' => $members->mapWithKeys(fn (TripMember $m) => [$m->getKey() => (string) $m->units])->all(),
        ];
    }

    /** Refused unless the trip is open; $lock takes its row (as settling does) inside the caller's transaction. */
    protected function mustBeOpen(Trip $trip, bool $lock = true): void
    {
        $query = Trip::query()->whereKey($trip->getKey());
        $status = ($lock ? $query->lockForUpdate() : $query)->value('status');
        if ($status !== 'open') {
            throw new BooksException($status === 'void'
                ? __('This :trip is void: it cannot be changed.', ['trip' => $this->word()])
                : __('This :trip is settled: it cannot be changed.', ['trip' => $this->word()]));
        }
    }

    /** "trip", "harvest"...: the shop's word, for messages. */
    protected function word(): string
    {
        return mb_strtolower(__(Setting::current()?->word('trip') ?? 'Trip'));
    }

    /** Share units as stored: a number from 0 to 1000, to the thousandth. */
    protected static function units(string $units): string
    {
        $text = trim($units);
        if (! preg_match('/^(\d+(\.\d*)?|\.\d+)$/', $text)) {
            throw new BooksException(__('Share units are a number, zero or more.'));
        }
        $milli = Num::toInt($text, Num::QUANTITY);
        if ($milli > 1000000) {
            throw new BooksException(__('Share units are 1000 at most.'));
        }

        return Num::toDecimal($milli, Num::QUANTITY);
    }

    protected static function cut(?float $ownerCutPct): ?float
    {
        return $ownerCutPct !== null && $ownerCutPct > 0 ? min(100, $ownerCutPct) : null;
    }
}
