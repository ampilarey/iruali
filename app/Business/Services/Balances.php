<?php

namespace App\Business\Services;

use App\Business\Models\Account;
use App\Business\Models\Doc;
use App\Business\Models\EntryLine;
use App\Business\Models\Party;
use App\Business\Support\Num;
use Illuminate\Support\Collection;

/**
 * Who the shop owes and who owes the shop, with how late (pages and Telegram share these). Only the
 * account that matters counts: what is owed to suppliers, or owed by customers; a person who is also
 * a worker or on the other side of trade is not netted off.
 */
class Balances
{
    public function __construct(protected Books $books) {}

    /**
     * Suppliers the shop owes (part 4), the most overdue first.
     *
     * @return Collection<int, array{party: Party, owed: int, late: int, open: int}>
     */
    public function owedToSuppliers(): Collection
    {
        return $this->list('purchase', -1);
    }

    /**
     * Suppliers holding credit (paid more than they billed): what I owe less these equals the books.
     *
     * @return Collection<int, array{party: Party, credit: int}>
     */
    public function supplierCredits(): Collection
    {
        return $this->credits('payable', 1);
    }

    /**
     * Customers holding credit (paid more than they were billed).
     *
     * @return Collection<int, array{party: Party, credit: int}>
     */
    public function customerCredits(): Collection
    {
        return $this->credits('receivable', -1);
    }

    /** The accounts a person's balance is kept in, each apart, in the order the closed shop's summary shows them */
    public const PERSON_ACCOUNTS = ['receivable', 'payable', 'wages_owed', 'shares_owed'];

    /**
     * Everyone the shop owes or who owes it, by name, with each account kept apart: a closed shop's
     * read-only summary (My Account → Business records). What a customer owes is not netted off against
     * the wages or shares the shop owes the same person, nor what a boat is owed for its catch against
     * the ice it bought: a debt each way is shown each way. Each balance in laari: above zero they owe
     * the shop, below zero the shop owes them. One grouped sum over the books, however many people.
     *
     * @return Collection<int, array{party: Party, balances: array<string, int>}> balances: account key => laari, none at zero
     */
    public function everyone(): Collection
    {
        $balances = $this->balancesByPerson();

        return Party::query()->whereIn('id', array_keys($balances))->orderBy('name')->get()
            ->map(fn (Party $party) => ['party' => $party, 'balances' => $balances[(int) $party->getKey()]])->values();
    }

    /** @return array<int, array<string, int>> person id => account key => balance in laari, leaving out every balance at zero */
    protected function balancesByPerson(): array
    {
        $keys = Account::query()->whereIn('key', self::PERSON_ACCOUNTS)->pluck('key', 'id')->all();
        $rows = EntryLine::query()->whereNotNull('party_id')->whereIn('account_id', array_keys($keys))->groupBy('party_id', 'account_id')->toBase()
            ->selectRaw('party_id, account_id, COALESCE(SUM(debit), 0) AS debits, COALESCE(SUM(credit), 0) AS credits')->get();
        $balances = [];
        foreach ($rows as $row) {
            $balance = Num::toInt((string) $row->debits, Num::MONEY) - Num::toInt((string) $row->credits, Num::MONEY);
            if ($balance !== 0) {
                $balances[(int) $row->party_id][(string) $keys[(int) $row->account_id]] = $balance;
            }
        }
        $order = array_flip(self::PERSON_ACCOUNTS);

        return array_map(fn (array $byAccount) => array_replace(array_intersect_key($order, $byAccount), $byAccount), $balances);
    }

    /** @return Collection<int, array{party: Party, credit: int}> */
    protected function credits(string $account, int $sign): Collection
    {
        return $this->people()
            ->map(fn (Party $party) => ['party' => $party, 'credit' => $sign * $this->books->partyBalanceIn($account, $party)])
            ->where('credit', '>', 0)->values();
    }

    /** @return Collection<int, Party> */
    protected function people(): Collection
    {
        return Party::query()->whereIn('id', EntryLine::query()->whereNotNull('party_id')->select('party_id'))->get();
    }

    /**
     * Customers who owe the shop (part 5), the most overdue first.
     *
     * @return Collection<int, array{party: Party, owed: int, late: int, open: int}>
     */
    public function owedByCustomers(): Collection
    {
        return $this->list('sale', 1);
    }

    /** @return Collection<int, array{party: Party, owed: int, late: int, open: int}> */
    protected function list(string $kind, int $sign): Collection
    {
        $open = Doc::query()->where('kind', $kind)->where('status', 'posted')->whereColumn('paid', '<', 'total')->get()->groupBy('party_id');

        $account = $kind === 'purchase' ? 'payable' : 'receivable';

        return $this->people()
            ->map(fn (Party $party) => [
                'party' => $party,
                'owed' => $sign * $this->books->partyBalanceIn($account, $party),
                'late' => (int) ($open->get($party->getKey())?->max(fn (Doc $doc) => $doc->daysLate()) ?? 0),
                'open' => (int) ($open->get($party->getKey())?->count() ?? 0),
            ])
            ->where('owed', '>', 0)
            ->filter(fn (array $row) => $this->keeps($row, $kind))
            ->sortBy([['late', 'desc'], ['owed', 'desc']])->values();
    }

    /**
     * A person with open documents, or one of the right sort (an opening balance has no document).
     *
     * @param  array{party: Party, owed: int, late: int, open: int}  $row
     */
    protected function keeps(array $row, string $kind): bool
    {
        return $row['open'] > 0 || ($kind === 'purchase' ? $row['party']->is_supplier : $row['party']->is_customer);
    }
}
