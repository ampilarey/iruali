<?php

namespace App\Business\Services;

use App\Business\Models\Account;
use App\Business\Models\Asset;
use App\Business\Models\Expense;
use App\Business\Models\Item;
use App\Business\Models\Party;
use App\Business\Models\Setting;
use App\Business\Models\Trip;
use App\Business\Models\TripMember;
use App\Business\Models\TripOutput;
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
 * asset's next trip. Once settled a trip is fixed.
 */
class TripService
{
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
            $trip = Trip::query()->create([
                'asset_id' => $asset->getKey(),
                'name' => mb_substr(trim($name), 0, 100),
                'started_on' => Carbon::parse($date)->toDateString(),
                'loss_rule' => in_array($lossRule, ['owner', 'carry'], true) ? $lossRule : (Setting::current()?->loss_rule ?: 'owner'),
                'owner_cut_pct' => $ownerCutPct !== null && $ownerCutPct > 0 ? min(100, $ownerCutPct) : null,
                'created_by' => $by?->getKey() ?? auth()->id(),
            ]);
            // A loss the asset's last settled trip passed on, not yet taken by another trip
            $last = Trip::query()->where('asset_id', $asset->getKey())->where('status', 'settled')->where('carry_out', '>', 0)
                ->whereNotIn('id', Trip::query()->whereNotNull('carried_from_id')->select('carried_from_id'))->latest('settled_at')->first();
            if ($last !== null) {
                $trip->forceFill(['carried_in' => $last->carry_out, 'carried_from_id' => $last->getKey()])->save();
            }
            $trip->members()->create(['party_id' => null, 'role' => 'asset', 'units' => $asset->unitsFor('asset')]);
            foreach ($workers as $partyId => $role) {
                $this->setMember($trip, Party::query()->findOrFail($partyId), $role, null);
            }

            return $trip->refresh();
        });
    }

    /** Add a worker, or change their role and units (from the asset's plan when not given). */
    public function setMember(Trip $trip, Party $party, string $role, ?string $units): TripMember
    {
        $this->mustBeOpen($trip);
        $role = mb_substr(trim($role) ?: 'crew', 0, 30);
        $units ??= $trip->asset?->unitsFor($role) ?? '1';
        if (! is_numeric($units) || (float) $units < 0) {
            throw new BooksException(__('Share units are a number, zero or more.'));
        }
        $member = TripMember::query()->firstOrNew(['trip_id' => $trip->getKey(), 'party_id' => $party->getKey()]);
        $member->fill(['role' => $role, 'units' => $units])->save();

        return $member;
    }

    /** Change the asset's own units for this trip. */
    public function setAssetUnits(Trip $trip, string $units): void
    {
        $this->mustBeOpen($trip);
        if (! is_numeric($units) || (float) $units < 0) {
            throw new BooksException(__('Share units are a number, zero or more.'));
        }
        TripMember::query()->where('trip_id', $trip->getKey())->whereNull('party_id')->update(['units' => $units]);
    }

    public function removeMember(Trip $trip, TripMember $member): void
    {
        $this->mustBeOpen($trip);
        if ($member->party_id === null) {
            throw new BooksException(__('The asset always takes part; set its units to zero instead.'));
        }
        $member->delete();
    }

    /** An expense for the trip: part 6's expense with the trip set. */
    public function expense(Trip $trip, Account $category, int $amount, CarbonInterface|string $date, ?Account $paidFrom, ?Party $party = null, ?string $note = null, ?User $by = null): Expense
    {
        $this->mustBeOpen($trip);

        return $this->money->expense($category, $amount, $date, $paidFrom, $party, false, $note, null, $trip->getKey(), $by);
    }

    /**
     * What came back: $quantity (thousandths) at $price (laari each, this trip's price), into the
     * shop's own stock (received at that price, booked as trip income) or sold to $buyer (an invoice).
     */
    public function output(Trip $trip, ?Item $item, string $description, int $quantity, int $price, string $destination, ?Party $buyer = null, ?User $by = null): TripOutput
    {
        $this->mustBeOpen($trip);
        if ($quantity <= 0 || $price < 0) {
            throw new BooksException(__('Each line needs a quantity above zero and a price.'));
        }
        $item = $item !== null ? Item::query()->find($item->getKey()) : null; // read again, through the shop's scope
        if ($destination === 'stock' && ($item === null || ! $item->tracks_stock)) {
            throw new BooksException(__('Pick a stock item to take it into your stock.'));
        }
        if ($destination === 'sold' && $buyer === null) {
            throw new BooksException(__('Pick who bought it.'));
        }
        $total = Num::lineTotal($price, $quantity);
        $label = trim($description) ?: (string) $item?->name;

        return DB::transaction(function () use ($trip, $item, $label, $quantity, $price, $total, $destination, $buyer, $by) {
            $output = TripOutput::query()->create([
                'trip_id' => $trip->getKey(), 'item_id' => $item?->getKey(), 'description' => mb_substr($label, 0, 200),
                'quantity' => Num::toDecimal($quantity, Num::QUANTITY), 'price' => Num::toDecimal($price, Num::MONEY), 'total' => Num::toDecimal($total, Num::MONEY),
                'destination' => $destination === 'sold' ? 'sold' : 'stock', 'party_id' => $buyer?->getKey(),
            ]);
            if ($destination === 'sold' && $buyer !== null) {
                // Sold straight from the trip: an invoice line in words (it never was in the shop's stock)
                $doc = $this->docs->sale($buyer, today(), [['description' => $label.' ('.$trip->name.')', 'quantity' => $quantity, 'unit_price' => $price]], null, null, null, true, $by);
                $output->forceFill(['doc_id' => $doc->getKey(), 'entry_id' => $doc->entry_id])->save();
            } elseif ($item !== null) {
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
     * Every figure of the settlement, before it is confirmed. Amounts in laari.
     *
     * @return array{income: int, expenses: int, carried_in: int, profit: int, owner_cut: int, to_share: int, shares: array<int, int>, carry_out: int, units: array<int, string>}
     */
    public function figures(Trip $trip): array
    {
        $income = (int) $trip->outputs()->get()->sum(fn (TripOutput $o) => Num::toInt((string) $o->total, Num::MONEY));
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
            // Units to hundredths, as whole numbers; workers' shares rounded down, the asset takes what is left
            $weights = $members->mapWithKeys(fn (TripMember $m) => [$m->getKey() => Num::toInt((string) $m->units, Num::MONEY)])->all();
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

    /** Settle the trip: workers' shares are booked as owed to them; then the trip is fixed. */
    public function settle(Trip $trip, ?User $by = null): Trip
    {
        return DB::transaction(function () use ($trip, $by) {
            $locked = Trip::query()->whereKey($trip->getKey())->lockForUpdate()->first();
            if ($locked === null || ! $locked->isOpen()) {
                throw new BooksException(__('This trip is already settled.'));
            }
            $figures = $this->figures($locked);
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

    /** What a worker is owed in shares (all trips, less what has been paid), in laari. */
    public function sharesOwed(Party $worker): int
    {
        return -$this->books->partyBalanceIn('shares_owed', $worker);
    }

    protected function mustBeOpen(Trip $trip): void
    {
        $status = Trip::query()->whereKey($trip->getKey())->value('status');
        if ($status !== 'open') {
            throw new BooksException(__('This trip is settled: it cannot be changed.'));
        }
    }
}
