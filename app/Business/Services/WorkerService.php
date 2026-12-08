<?php

namespace App\Business\Services;

use App\Business\Models\Party;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Workers and pay (docs/BUSINESS_TOOLS_BUILD.md, part 11): wages due for a period and bonuses are an
 * expense booked as wages owed to the worker; a deduction takes from what is owed. Payments to a
 * worker are payments against wages owed (PaymentService), so one made before anything is due is an
 * advance: the worker then owes it back, and the next wages pay it off, carrying over what is left.
 */
class WorkerService
{
    public const KINDS = ['wage', 'bonus', 'deduction'];

    public function __construct(protected Books $books) {}

    public function entry(Party $worker, string $kind, int $amount, CarbonInterface|string $date, ?string $note = null, ?User $by = null): void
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
        $this->books->post($date, $label, $lines, 'wage', $worker->getKey(), $by);
    }

    /** What the shop owes a worker in wages (below zero: an advance they owe back), in laari. */
    public function wagesOwed(Party $worker): int
    {
        return -$this->books->partyBalanceIn('wages_owed', $worker);
    }

    /**
     * Every worker with what they are owed in wages and in shares.
     *
     * @return Collection<int, array{party: Party, wages: int, shares: int, total: int}>
     */
    public function owedToAll(): Collection
    {
        return Party::query()->active()->where('is_worker', true)->orderBy('name')->get()->map(function (Party $worker) {
            $wages = $this->wagesOwed($worker);
            $shares = -$this->books->partyBalanceIn('shares_owed', $worker);

            return ['party' => $worker, 'wages' => $wages, 'shares' => $shares, 'total' => $wages + $shares];
        });
    }
}
