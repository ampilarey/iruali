<?php

namespace App\Business\Services;

use App\Business\Models\Doc;
use App\Business\Models\EntryLine;
use App\Business\Models\Party;
use Illuminate\Support\Collection;

/** Who the shop owes and who owes the shop, with how late (pages and Telegram share these). */
class Balances
{
    public function __construct(protected Books $books) {}

    /**
     * Suppliers the shop owes (part 4), the most overdue first.
     *
     * @return Collection<int, array{party: Party, owed: int, late: int, open: int<0, max>}>
     */
    public function owedToSuppliers(): Collection
    {
        return $this->list('purchase', -1);
    }

    /**
     * Customers who owe the shop (part 5), the most overdue first.
     *
     * @return Collection<int, array{party: Party, owed: int, late: int, open: int<0, max>}>
     */
    public function owedByCustomers(): Collection
    {
        return $this->list('sale', 1);
    }

    /** @return Collection<int, array{party: Party, owed: int, late: int, open: int<0, max>}> */
    protected function list(string $kind, int $sign): Collection
    {
        $open = Doc::query()->where('kind', $kind)->where('status', 'posted')->whereColumn('paid', '<', 'total')->get()->groupBy('party_id');

        return Party::query()->whereIn('id', EntryLine::query()->whereNotNull('party_id')->select('party_id'))->get()
            ->map(fn (Party $party) => [
                'party' => $party,
                'owed' => $sign * $this->books->partyBalance($party),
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
     * @param  array{party: Party, owed: int, late: int, open: int<0, max>}  $row
     */
    protected function keeps(array $row, string $kind): bool
    {
        return $row['open'] > 0 || ($kind === 'purchase' ? $row['party']->is_supplier : $row['party']->is_customer);
    }
}
