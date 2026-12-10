<?php

namespace App\Business\Services;

use App\Business\Models\Account;
use App\Business\Models\EntryLine;
use App\Business\Support\Num;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The reports (docs/BUSINESS_TOOLS_BUILD.md, part 6), all from the books: profit for a period, what
 * the shop owns and owes on a day, money in and out, GST, and every entry for an accountant.
 * Amounts in laari.
 */
class Reports
{
    public function __construct(protected Books $books) {}

    /**
     * @return array{income: list<array{name: string, amount: int}>, sales: int, cogs: int, gross: int, expenses: list<array{name: string, amount: int}>, total_expenses: int, net: int}
     */
    public function profit(CarbonInterface|string $from, CarbonInterface|string $to): array
    {
        $sums = $this->sums($from, $to);
        $income = $expenses = [];
        $sales = $cogs = $totalExpenses = 0;
        foreach (Account::query()->whereIn('type', ['income', 'expense'])->orderBy('sort')->orderBy('name')->get() as $account) {
            $balance = $sums[$account->getKey()] ?? 0;
            if ($balance === 0) {
                continue;
            }
            if ($account->type === 'income') {
                $income[] = ['name' => $account->label(), 'amount' => -$balance];
                $sales += -$balance;
            } elseif ($account->key === 'cogs') {
                $cogs += $balance;
            } else {
                $expenses[] = ['name' => $account->label(), 'amount' => $balance];
                $totalExpenses += $balance;
            }
        }

        return ['income' => $income, 'sales' => $sales, 'cogs' => $cogs, 'gross' => $sales - $cogs, 'expenses' => $expenses, 'total_expenses' => $totalExpenses, 'net' => $sales - $cogs - $totalExpenses];
    }

    /**
     * What the shop owns and owes at the end of a day. Assets = liabilities + the owner's money + profit kept.
     *
     * @return array{assets: list<array{name: string, amount: int}>, liabilities: list<array{name: string, amount: int}>, equity: list<array{name: string, amount: int}>, total_assets: int, total_liabilities: int, profit: int, total_equity: int}
     */
    public function position(CarbonInterface|string $at): array
    {
        $sums = $this->sums(null, $at);
        $out = ['assets' => [], 'liabilities' => [], 'equity' => []];
        $totals = ['asset' => 0, 'liability' => 0, 'equity' => 0, 'income' => 0, 'expense' => 0];
        foreach (Account::query()->orderBy('sort')->orderBy('name')->get() as $account) {
            $balance = $sums[$account->getKey()] ?? 0;
            $totals[$account->type] += $balance;
            if ($balance === 0 || ! in_array($account->type, ['asset', 'liability', 'equity'], true)) {
                continue;
            }
            $key = ['asset' => 'assets', 'liability' => 'liabilities', 'equity' => 'equity'][$account->type];
            $out[$key][] = ['name' => $account->label(), 'amount' => $account->type === 'asset' ? $balance : -$balance];
        }
        $profit = -($totals['income'] + $totals['expense']);

        return $out + ['total_assets' => $totals['asset'], 'total_liabilities' => -$totals['liability'], 'profit' => $profit, 'total_equity' => -$totals['equity'] + $profit];
    }

    /**
     * Money in and out of each cash or bank account in a period.
     *
     * @return list<array{name: string, opening: int, in: int, out: int, closing: int}>
     */
    public function money(CarbonInterface|string $from, CarbonInterface|string $to): array
    {
        $rows = [];
        $before = Carbon::parse($from)->subDay();
        foreach (Account::query()->where('is_money', true)->orderBy('sort')->get() as $account) {
            $lines = EntryLine::query()->where('account_id', $account->getKey())->join('biz_entries', 'biz_entries.id', '=', 'biz_entry_lines.entry_id')
                ->whereDate('biz_entries.date', '>=', Carbon::parse($from)->toDateString())->whereDate('biz_entries.date', '<=', Carbon::parse($to)->toDateString())
                ->toBase()->selectRaw('COALESCE(SUM(biz_entry_lines.debit), 0) AS d, COALESCE(SUM(biz_entry_lines.credit), 0) AS c')->first();
            $opening = $this->books->balance($account, null, $before);
            $in = Num::toInt((string) ($lines->d ?? '0'), Num::MONEY);
            $out = Num::toInt((string) ($lines->c ?? '0'), Num::MONEY);
            $rows[] = ['name' => $account->label(), 'opening' => $opening, 'in' => $in, 'out' => $out, 'closing' => $opening + $in - $out];
        }

        return $rows;
    }

    /** @return array{sales: int, purchases: int, due: int} GST on sales, GST on purchases, and what is due to MIRA */
    public function gst(CarbonInterface|string $from, CarbonInterface|string $to): array
    {
        $sales = -$this->books->balance('gst_sales', $from, $to);
        $purchases = $this->books->balance('gst_purchases', $from, $to);

        return ['sales' => $sales, 'purchases' => $purchases, 'due' => $sales - $purchases];
    }

    /**
     * Every entry line in a period, with its account's name: for an accountant.
     *
     * @return Collection<int, array{date: string, entry: int, description: string, account: string, person: string, debit: string, credit: string}>
     */
    public function everything(CarbonInterface|string $from, CarbonInterface|string $to): Collection
    {
        return EntryLine::query()->join('biz_entries', 'biz_entries.id', '=', 'biz_entry_lines.entry_id')
            ->join('biz_accounts', 'biz_accounts.id', '=', 'biz_entry_lines.account_id')
            ->leftJoin('biz_parties', 'biz_parties.id', '=', 'biz_entry_lines.party_id')
            ->whereDate('biz_entries.date', '>=', Carbon::parse($from)->toDateString())->whereDate('biz_entries.date', '<=', Carbon::parse($to)->toDateString())
            ->orderBy('biz_entries.date')->orderBy('biz_entries.id')->orderBy('biz_entry_lines.id')
            ->toBase()->get(['biz_entries.date', 'biz_entries.id as entry', 'biz_entries.description', 'biz_accounts.name as account', 'biz_parties.name as person', 'biz_entry_lines.debit', 'biz_entry_lines.credit'])
            ->map(fn ($row) => [
                'date' => Carbon::parse((string) $row->date)->toDateString(),
                'entry' => (int) $row->entry,
                'description' => (string) $row->description,
                'account' => (string) $row->account,
                'person' => (string) ($row->person ?? ''),
                'debit' => (string) $row->debit,
                'credit' => (string) $row->credit,
            ])->values();
    }

    /** @return array<int, int> account id => balance (debit − credit) in laari, for entries in the period */
    protected function sums(CarbonInterface|string|null $from, CarbonInterface|string $to): array
    {
        return EntryLine::query()->join('biz_entries', 'biz_entries.id', '=', 'biz_entry_lines.entry_id')
            ->when($from !== null, fn ($q) => $q->whereDate('biz_entries.date', '>=', Carbon::parse($from)->toDateString()))
            ->whereDate('biz_entries.date', '<=', Carbon::parse($to)->toDateString())
            ->groupBy('biz_entry_lines.account_id')
            ->toBase()->selectRaw('biz_entry_lines.account_id AS a, SUM(biz_entry_lines.debit) - SUM(biz_entry_lines.credit) AS b')
            ->pluck('b', 'a')->map(fn ($value) => Num::toInt((string) $value, Num::MONEY))->all();
    }
}
