<?php

namespace App\Business\Services;

use App\Business\Models\Entry;
use App\Business\Models\EntryLine;
use App\Business\Models\Party;
use App\Business\Support\Num;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Workers and pay (docs/BUSINESS_TOOLS_BUILD.md, part 11): wages due for a period and bonuses are an
 * expense booked as wages owed to the worker; a deduction takes from what is owed. Payments to a
 * worker are payments against wages owed (PaymentService), so one made before anything is due is an
 * advance: the worker then owes it back, and the next wages pay it off, carrying over what is left.
 *
 * Each wage, bonus or deduction is its own entry (source_type the kind, source_id the worker), undone
 * by a reversing entry like every other record.
 */
class WorkerService
{
    public const KINDS = ['wage', 'bonus', 'deduction'];

    public function __construct(protected Books $books) {}

    public function entry(Party $worker, string $kind, int $amount, CarbonInterface|string $date, ?string $note = null, ?User $by = null): Entry
    {
        if (! in_array($kind, self::KINDS, true) || $amount <= 0) {
            throw new BooksException(__('An amount above zero is needed.'));
        }
        if (Party::query()->whereKey($worker->getKey())->doesntExist()) {
            throw new BooksException('That worker is not one of this shop\'s.');
        }
        $label = ['wage' => __('Wages'), 'bonus' => __('Bonus'), 'deduction' => __('Deduction')][$kind].': '.$worker->name.($note ? ' ('.mb_substr($note, 0, 100).')' : '');
        $lines = $kind === 'deduction'
            ? [['account' => 'wages_owed', 'party' => $worker, 'debit' => $amount], ['account' => 'expense.wages', 'credit' => $amount]]
            : [['account' => 'expense.wages', 'debit' => $amount], ['account' => 'wages_owed', 'party' => $worker, 'credit' => $amount]];

        return $this->books->post($date, $label, $lines, $kind, $worker->getKey(), $by);
    }

    /** Undo one of this worker's wages, bonuses or deductions with its reversing entry (refused on a closed day). */
    public function undo(Party $worker, int $entryId, ?User $by = null): Entry
    {
        $entry = Entry::query()->whereIn('source_type', self::KINDS)->where('source_id', $worker->getKey())->whereNull('reverses_id')->findOrFail($entryId);

        return $this->books->reverse($entry, null, $by);
    }

    /** What the shop owes a worker in wages (below zero: an advance they owe back), in laari. */
    public function wagesOwed(Party $worker): int
    {
        return -$this->books->partyBalanceIn('wages_owed', $worker);
    }

    /**
     * The people on the workers' list: everyone ticked as a worker and not archived, and anyone else
     * (archived, or no longer ticked) still owed wages or shares, or owing an advance back. With
     * $everPaid, also anyone ticked as a worker or ever booked wages or shares: whose page opens.
     *
     * @return Builder<Party>
     */
    public function people(bool $everPaid = false): Builder
    {
        $lines = EntryLine::query()->whereNotNull('party_id')->whereIn('account_id', [$this->books->account('wages_owed')->getKey(), $this->books->account('shares_owed')->getKey()])
            ->groupBy('party_id');
        $ids = ($everPaid ? $lines : $lines->havingRaw('SUM(debit) <> SUM(credit)'))->pluck('party_id')->all();

        return Party::query()->where(fn (Builder $q) => $q->where(fn (Builder $q) => $q->where('is_worker', true)->when(! $everPaid, fn (Builder $q) => $q->where('archived', false)))->orWhereIn('id', $ids));
    }

    /**
     * Every worker with what they are owed in wages and in shares.
     *
     * @return Collection<int, array{party: Party, wages: int, shares: int, total: int}>
     */
    public function owedToAll(): Collection
    {
        return $this->people()->orderBy('name')->get()->map(function (Party $worker) {
            $wages = $this->wagesOwed($worker);
            $shares = -$this->books->partyBalanceIn('shares_owed', $worker);

            return ['party' => $worker, 'wages' => $wages, 'shares' => $shares, 'total' => $wages + $shares];
        });
    }

    /**
     * A worker's statement between two days: their wages and shares lines, what they are owed after
     * each (above zero: the shop owes them), and the totals the plan asks for. Wages are after bonuses
     * and deductions; of each payment of wages, the part beyond what was owed at the time is an advance.
     * An undone line and its undoing are left out of the figures (they cancel) and shown as undone.
     *
     * @return array{opening: int, closing: int, wages: int, shares: int, other: int, paid: int, advances: int,
     *     rows: list<array{date: Carbon, description: string, kind: string, entry_id: int, source_id: ?int, against: string, amount: int, advance: int, balance: int, undone: bool}>}
     */
    public function statement(Party $worker, CarbonInterface|string $from, CarbonInterface|string $to): array
    {
        $fromDay = Carbon::parse($from)->startOfDay();
        $toDay = Carbon::parse($to)->startOfDay();
        $wagesId = $this->books->account('wages_owed')->getKey();
        $sharesId = $this->books->account('shares_owed')->getKey();
        $lines = EntryLine::query()->where('party_id', $worker->getKey())->whereIn('account_id', [$wagesId, $sharesId])
            ->join('biz_entries', 'biz_entries.id', '=', 'biz_entry_lines.entry_id')
            ->whereDate('biz_entries.date', '<=', $toDay->toDateString())
            ->orderBy('biz_entries.date')->orderBy('biz_entries.id')->orderBy('biz_entry_lines.id')
            ->get(['biz_entry_lines.*', 'biz_entries.date as entry_date', 'biz_entries.description as entry_description', 'biz_entries.source_type as entry_source_type',
                'biz_entries.source_id as entry_source_id', 'biz_entries.reverses_id as entry_reverses_id', 'biz_entries.reversed_by_id as entry_reversed_by_id']);

        $out = ['opening' => 0, 'closing' => 0, 'wages' => 0, 'shares' => 0, 'other' => 0, 'paid' => 0, 'advances' => 0, 'rows' => []];
        $wages = 0; // owed in wages so far: below zero, an advance still owed back
        $all = 0;
        foreach ($lines as $line) {
            $date = Carbon::parse((string) $line->getAttribute('entry_date'))->startOfDay();
            $source = (string) $line->getAttribute('entry_source_type');
            $isWages = (int) $line->account_id === (int) $wagesId;
            $amount = Num::toInt((string) $line->credit, Num::MONEY) - Num::toInt((string) $line->debit, Num::MONEY);
            $kind = match (true) {
                $source === 'payment' => 'payment',
                in_array($source, self::KINDS, true) => $source,
                ! $isWages => 'share',
                default => $source === 'opening' ? 'opening' : 'other',
            };
            $row = [
                'date' => $date,
                'description' => (string) ($line->memo ?: $line->getAttribute('entry_description')),
                'kind' => $kind,
                'entry_id' => (int) $line->entry_id,
                'source_id' => $line->getAttribute('entry_source_id') !== null ? (int) $line->getAttribute('entry_source_id') : null,
                'against' => $isWages ? 'wages_owed' : 'shares_owed',
                'amount' => $amount,
                'advance' => 0,
                'balance' => $all,
                'undone' => false,
            ];
            if ($line->getAttribute('entry_reverses_id') !== null || $line->getAttribute('entry_reversed_by_id') !== null) {
                // Undone (same day as its undoing): shown once, in neither the figures nor the balance
                if ($line->getAttribute('entry_reverses_id') === null && $date->gte($fromDay)) {
                    $out['rows'][] = ['undone' => true] + $row;
                }

                continue;
            }
            if ($kind === 'payment' && $isWages && $amount < 0) {
                $row['advance'] = max(0, -($wages + $amount)) - max(0, -$wages);
            }
            if ($isWages) {
                $wages += $amount;
            }
            $all += $amount;
            if ($date->lt($fromDay)) {
                $out['opening'] = $all;

                continue;
            }
            if (in_array($kind, self::KINDS, true)) {
                $out['wages'] += $amount;
            } elseif ($kind === 'share') {
                $out['shares'] += $amount;
            } elseif ($kind === 'payment') {
                $out['paid'] += -$amount - $row['advance'];
                $out['advances'] += $row['advance'];
            } else {
                $out['other'] += $amount;
            }
            $out['rows'][] = ['balance' => $all] + $row;
        }
        $out['closing'] = $all;

        return $out;
    }
}
