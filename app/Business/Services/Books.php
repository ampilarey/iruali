<?php

namespace App\Business\Services;

use App\Business\Models\Account;
use App\Business\Models\Entry;
use App\Business\Models\EntryLine;
use App\Business\Models\Party;
use App\Business\Models\Setting;
use App\Business\Support\BusinessContext;
use App\Business\Support\Num;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A shop's books (docs/BUSINESS_TOOLS_BUILD.md → "One writer for stock, one for the books"): the only
 * code that writes entries. An entry's debits equal its credits, or it is refused; an entry is never
 * changed, only undone by a reversing entry; nothing is posted or reversed on or before the day the
 * books are closed through. Works on the shop BusinessContext has set (every model is kept to it).
 *
 * Amounts in and out are laari (integers) or decimal text; sums are done in laari (Num), never floats.
 * Balances are debit minus credit: for a person, above zero they owe the shop, below zero the shop
 * owes them.
 */
class Books
{
    /**
     * The accounts every shop starts with: key => [name, type, is money]. Expense accounts follow from
     * config('business.expense_categories') and the shop's kind of business (key "expense.fuel"...).
     */
    public const STARTING = [
        'cash' => ['Cash', 'asset', true],
        'bank' => ['Bank', 'asset', true],
        'receivable' => ['Owed by customers', 'asset', false],
        'stock' => ['Stock', 'asset', false],
        'gst_purchases' => ['GST on purchases', 'asset', false],
        'payable' => ['Owed to suppliers', 'liability', false],
        'gst_sales' => ['GST on sales', 'liability', false],
        'wages_owed' => ['Wages owed', 'liability', false],
        'shares_owed' => ['Shares owed', 'liability', false],
        'owner' => ['Owner\'s money', 'equity', false],
        'sales' => ['Sales', 'income', false],
        'trip_income' => ['Trip income', 'income', false],
        'cogs' => ['Cost of goods sold', 'expense', false],
        'stock_change' => ['Stock gain or loss', 'expense', false],
        'shares' => ['Crew and worker shares', 'expense', false],
    ];

    /** Make the starting accounts the shop does not have yet (safe to call any number of times). */
    public function ensureAccounts(): void
    {
        BusinessContext::requireShopId();
        $have = Account::query()->whereNotNull('key')->pluck('key')->all();
        $sort = 0;
        foreach (self::STARTING as $key => [$name, $type, $money]) {
            $sort += 10;
            if (! in_array($key, $have, true)) {
                Account::query()->create(['key' => $key, 'name' => $name, 'type' => $type, 'is_money' => $money, 'sort' => $sort]);
            }
        }
        foreach ($this->expenseCategories() as $key => $name) {
            $sort += 10;
            if (! in_array('expense.'.$key, $have, true)) {
                Account::query()->create(['key' => 'expense.'.$key, 'name' => $name, 'type' => 'expense', 'sort' => $sort]);
            }
        }
    }

    /** @return array<string, string> the general expense categories and the shop's kind's own */
    public function expenseCategories(): array
    {
        $kind = Setting::current()?->kind;

        return array_merge((array) config('business.expense_categories'), (array) config('business.kinds.'.$kind.'.expenses', []));
    }

    /** A starting account by its key (made if missing). */
    public function account(string $key): Account
    {
        $account = Account::query()->where('key', $key)->first();
        if ($account === null) {
            $this->ensureAccounts();
            $account = Account::query()->where('key', $key)->first();
        }

        return $account ?? throw new BooksException("There is no account '{$key}'.");
    }

    /**
     * Post an entry. Each line: ['account' => Account|key, 'party' => ?Party, 'debit' => laari|text,
     * 'credit' => laari|text, 'memo' => ?string]. Integers are laari; text is MVR ("12.50").
     *
     * @param  list<array{account: Account|string, party?: ?Party, debit?: int|string|null, credit?: int|string|null, memo?: ?string}>  $lines
     */
    public function post(CarbonInterface|string $date, string $description, array $lines, ?string $sourceType = null, ?int $sourceId = null, ?User $by = null): Entry
    {
        $day = Carbon::parse($date)->startOfDay();

        return DB::transaction(function () use ($day, $description, $lines, $sourceType, $sourceId, $by) {
            // The closed day is read with the settings row locked (shared: posts do not wait for each other),
            // so closing the books waits for a post in flight, and a post after the close sees it
            $this->mustBeOpen($day, true);
            if (count($lines) < 2) {
                throw new BooksException('An entry needs at least two lines.');
            }

            $rows = [];
            $debits = $credits = 0;
            foreach ($lines as $line) {
                $account = $line['account'] instanceof Account ? $line['account'] : $this->account($line['account']);
                // A line's account and person must be the shop's own (looked up again through its scope)
                if (Account::query()->whereKey($account->getKey())->doesntExist()) {
                    throw new BooksException('That account is not one of this shop\'s.');
                }
                $party = $line['party'] ?? null;
                if ($party !== null && Party::query()->whereKey($party->getKey())->doesntExist()) {
                    throw new BooksException('That person is not one of this shop\'s.');
                }
                $debit = $this->laari($line['debit'] ?? 0);
                $credit = $this->laari($line['credit'] ?? 0);
                if ($debit < 0 || $credit < 0 || ($debit > 0) === ($credit > 0)) {
                    throw new BooksException('Each line is either a debit or a credit, above zero.');
                }
                $debits += $debit;
                $credits += $credit;
                $rows[] = ['account_id' => $account->getKey(), 'party_id' => $party?->getKey(), 'debit' => Num::toDecimal($debit, Num::MONEY), 'credit' => Num::toDecimal($credit, Num::MONEY), 'memo' => isset($line['memo']) ? mb_substr((string) $line['memo'], 0, 255) : null];
            }
            if ($debits !== $credits) {
                throw new BooksException('This entry does not balance: debits '.Num::toDecimal($debits, Num::MONEY).', credits '.Num::toDecimal($credits, Num::MONEY).'.');
            }

            $entry = Entry::query()->create([
                'date' => $day->toDateString(),
                'description' => mb_substr(trim($description), 0, 255),
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'created_by' => $by?->getKey() ?? auth()->id(),
            ]);
            foreach ($rows as $row) {
                $entry->lines()->create($row);
            }

            return $entry->load('lines');
        });
    }

    /**
     * Undo an entry with its opposite, dated the same day. Refused when it is already undone, when it
     * undoes another entry, or when its day is closed.
     */
    public function reverse(Entry $entry, ?string $description = null, ?User $by = null): Entry
    {
        return DB::transaction(function () use ($entry, $description, $by) {
            $locked = Entry::query()->whereKey($entry->getKey())->lockForUpdate()->first();
            if ($locked === null) {
                throw new BooksException('That entry is not one of this shop\'s.');
            }
            if ($locked->reversed_by_id !== null || $locked->reverses_id !== null) {
                throw new BooksException($locked->reverses_id !== null ? 'This entry undoes another one: it cannot be undone itself.' : 'This entry has already been undone.');
            }
            $lines = $locked->lines()->with(['account', 'party'])->get()->map(fn (EntryLine $line) => [
                'account' => $line->account,
                'party' => $line->party,
                'debit' => Num::toInt((string) $line->credit, Num::MONEY),
                'credit' => Num::toInt((string) $line->debit, Num::MONEY),
                'memo' => $line->memo,
            ])->all();
            $reversal = $this->post($locked->date, $description ?? __('Undone: :entry', ['entry' => $locked->description]), $lines, $locked->source_type, $locked->source_id, $by);
            $reversal->forceFill(['reverses_id' => $locked->getKey()])->save();
            $locked->forceFill(['reversed_by_id' => $reversal->getKey()])->save();

            return $reversal;
        });
    }

    /** An account's balance (debit − credit) in laari, for entries dated from and to these days (both included). */
    public function balance(Account|string $account, CarbonInterface|string|null $from = null, CarbonInterface|string|null $to = null): int
    {
        $account = $account instanceof Account ? $account : $this->account($account);

        return $this->sum(EntryLine::query()->where('account_id', $account->getKey()), $from, $to);
    }

    /** What a person owes the shop (above zero) or the shop owes them (below zero), in laari, up to a day. */
    public function partyBalance(Party $party, CarbonInterface|string|null $to = null): int
    {
        return $this->sum(EntryLine::query()->where('party_id', $party->getKey()), null, $to);
    }

    /** A person's balance in one account (debit − credit, laari): e.g. the shares or wages owed to them. */
    public function partyBalanceIn(string $key, Party $party): int
    {
        return $this->sum(EntryLine::query()->where('party_id', $party->getKey())->where('account_id', $this->account($key)->getKey()), null, null);
    }

    /**
     * A person's statement between two days: the balance brought forward, each line with the balance
     * after it, and the balance at the end, all in laari. With $accounts (keys, e.g. ['payable']), only
     * the person's lines in those accounts: what a staff role may see of them.
     *
     * @param  list<string>  $accounts
     * @return array{opening: int, rows: list<array{date: Carbon, description: string, debit: int, credit: int, balance: int}>, closing: int}
     */
    public function statement(Party $party, CarbonInterface|string $from, CarbonInterface|string $to, array $accounts = []): array
    {
        $fromDay = Carbon::parse($from)->startOfDay();
        $toDay = Carbon::parse($to)->startOfDay();
        $ids = array_map(fn (string $key) => $this->account($key)->getKey(), $accounts);
        $balance = $opening = $this->sum(EntryLine::query()->where('party_id', $party->getKey())->when($ids !== [], fn ($q) => $q->whereIn('account_id', $ids)), null, $fromDay->copy()->subDay());

        $lines = EntryLine::query()->where('party_id', $party->getKey())->when($ids !== [], fn ($q) => $q->whereIn('biz_entry_lines.account_id', $ids))
            ->join('biz_entries', 'biz_entries.id', '=', 'biz_entry_lines.entry_id')
            // whereDate: compares the day alone, whatever the database stores with it
            ->whereDate('biz_entries.date', '>=', $fromDay->toDateString())->whereDate('biz_entries.date', '<=', $toDay->toDateString())
            ->orderBy('biz_entries.date')->orderBy('biz_entries.id')->orderBy('biz_entry_lines.id')
            ->get(['biz_entry_lines.*', 'biz_entries.date as entry_date', 'biz_entries.description as entry_description']);

        $rows = [];
        foreach ($lines as $line) {
            $debit = Num::toInt((string) $line->debit, Num::MONEY);
            $credit = Num::toInt((string) $line->credit, Num::MONEY);
            $balance += $debit - $credit;
            $rows[] = [
                'date' => Carbon::parse((string) $line->getAttribute('entry_date')),
                'description' => (string) ($line->memo ?: $line->getAttribute('entry_description')),
                'debit' => $debit,
                'credit' => $credit,
                'balance' => $balance,
            ];
        }

        return ['opening' => $opening, 'rows' => $rows, 'closing' => $balance];
    }

    /** Close the books through a day: nothing on or before it can be posted or undone again. */
    public function closeThrough(CarbonInterface|string $date): void
    {
        $day = Carbon::parse($date)->startOfDay();
        DB::transaction(function () use ($day) {
            // Locked for update: a post in flight (holding it shared) finishes first, and later posts see the close
            $settings = Setting::query()->lockForUpdate()->first() ?? throw new BooksException('Set up Business tools first.');
            if ($day->isFuture()) {
                throw new BooksException('The books can only be closed through today or an earlier day.');
            }
            if ($settings->closed_through !== null && $day->lt($settings->closed_through)) {
                throw new BooksException('The books are already closed through '.$settings->closed_through->format('j M Y').'.');
            }
            $settings->forceFill(['closed_through' => $day->toDateString()])->save();
        });
    }

    public function isClosed(CarbonInterface|string $date): bool
    {
        $closed = Setting::current()?->closed_through;

        return $closed !== null && Carbon::parse($date)->startOfDay()->lte($closed);
    }

    /** Refused on or before the day the books are closed through; $locked reads it with the settings row share-locked (inside a transaction). */
    protected function mustBeOpen(Carbon $day, bool $locked = false): void
    {
        $closed = ($locked ? Setting::query()->sharedLock()->first() : Setting::current())?->closed_through;
        if ($closed !== null && $day->lte($closed)) {
            throw new BooksException('The books are closed through '.$closed->format('j M Y').': nothing can be entered on or before that day.');
        }
    }

    /** @param  \Illuminate\Database\Eloquent\Builder<EntryLine>  $lines */
    protected function sum(\Illuminate\Database\Eloquent\Builder $lines, CarbonInterface|string|null $from, CarbonInterface|string|null $to): int
    {
        if ($from !== null || $to !== null) {
            $lines->whereHas('entry', function ($entry) use ($from, $to) {
                if ($from !== null) {
                    $entry->whereDate('date', '>=', Carbon::parse($from)->toDateString());
                }
                if ($to !== null) {
                    $entry->whereDate('date', '<=', Carbon::parse($to)->toDateString());
                }
            });
        }
        $totals = $lines->toBase()->selectRaw('COALESCE(SUM(debit), 0) AS debits, COALESCE(SUM(credit), 0) AS credits')->first();

        return Num::toInt((string) ($totals->debits ?? '0'), Num::MONEY) - Num::toInt((string) ($totals->credits ?? '0'), Num::MONEY);
    }

    protected function laari(int|string|float|null $amount): int
    {
        return is_int($amount) ? $amount : Num::toInt($amount, Num::MONEY);
    }
}
