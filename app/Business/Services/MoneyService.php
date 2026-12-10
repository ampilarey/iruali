<?php

namespace App\Business\Services;

use App\Business\Models\Account;
use App\Business\Models\Entry;
use App\Business\Models\Expense;
use App\Business\Models\Party;
use App\Business\Models\Transfer;
use App\Business\Support\BusinessContext;
use App\Business\Support\Num;
use App\Models\AiListing;
use App\Models\User;
use App\Services\Ai\ListingPhotos;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Money (docs/BUSINESS_TOOLS_BUILD.md, part 6): expenses paid now or owed, money moved between the
 * shop's cash and bank accounts, and the owner's own money put in or taken out. Each a book entry;
 * undone by reversing it.
 */
class MoneyService
{
    public function __construct(protected Books $books, protected DocService $docs) {}

    /**
     * An expense of $amount laari before GST. Paid now from $paidFrom, or owed to $party (then it is a
     * purchase from them, paid like any other).
     */
    public function expense(Account $category, int $amount, CarbonInterface|string $date, ?Account $paidFrom, ?Party $party = null, bool $gst = false, ?string $note = null, ?UploadedFile $receipt = null, ?int $tripId = null, ?User $by = null): Expense
    {
        // A current expense category of the shop's, not one the books fill by themselves (cost of goods, shares...)
        if (Account::query()->spendable()->whereKey($category->getKey())->doesntExist()) {
            throw new BooksException(__('Pick what the money was spent on.'));
        }
        if ($amount <= 0) {
            throw new BooksException(__('An expense needs an amount above zero.'));
        }
        if ($paidFrom === null && $party === null) {
            throw new BooksException(__('Say who it is owed to, or which account paid it.'));
        }
        if ($paidFrom !== null && ! $paidFrom->is_money) {
            throw new BooksException(__('Pay from or into a money account (cash or bank).'));
        }
        $basis = DocService::gstBasis();
        $tax = $gst && $basis > 0 ? Num::divideRounded($amount * $basis, 10000) : 0;
        $day = Carbon::parse($date)->startOfDay();
        // The photo is checked now, and kept only once the expense is posted (a refused one leaves no file)
        $jpeg = $receipt !== null ? $this->cleanReceipt($receipt) : null;
        $path = $jpeg !== null ? 'business/'.BusinessContext::requireShopId().'/receipts/'.Str::random(24).'.jpg' : null;

        try {
            return DB::transaction(function () use ($category, $amount, $tax, $day, $paidFrom, $party, $note, $path, $jpeg, $tripId, $by, $gst) {
                $expense = new Expense(['account_id' => $category->getKey(), 'date' => $day->toDateString(), 'party_id' => $party?->getKey(), 'paid_from_id' => $paidFrom?->getKey(), 'trip_id' => $tripId, 'note' => $note !== null ? mb_substr($note, 0, 300) : null, 'created_by' => $by?->getKey() ?? auth()->id()]);
                $expense->forceFill(['amount' => Num::toDecimal($amount, Num::MONEY), 'gst' => Num::toDecimal($tax, Num::MONEY), 'total' => Num::toDecimal($amount + $tax, Num::MONEY), 'receipt_path' => $path])->save();

                if ($paidFrom === null && $party !== null) {
                    $doc = $this->docs->purchase($party, $day, [['description' => $note ?: $category->name, 'quantity' => 1000, 'unit_price' => $amount, 'gst' => $gst, 'account' => $category]], null, null, $note, null, $by);
                    $expense->forceFill(['doc_id' => $doc->getKey(), 'entry_id' => $doc->entry_id])->save();
                } else {
                    $lines = [['account' => $category, 'debit' => $amount]]; // not tagged to the person: paid, nothing is owed
                    if ($tax > 0) {
                        $lines[] = ['account' => 'gst_purchases', 'debit' => $tax];
                    }
                    $lines[] = ['account' => $paidFrom, 'credit' => $amount + $tax];
                    $entry = $this->books->post($day, $category->name.($note ? ': '.$note : ''), $lines, 'expense', $expense->getKey(), $by);
                    $expense->forceFill(['entry_id' => $entry->getKey()])->save();
                }
                if ($path !== null && $jpeg !== null) {
                    Storage::disk(AiListing::DISK)->put($path, $jpeg);
                }

                return $expense;
            });
        } catch (\Throwable $e) {
            if ($path !== null) {
                Storage::disk(AiListing::DISK)->delete($path);
            }
            throw $e;
        }
    }

    public function voidExpense(Expense $expense, ?User $by = null): void
    {
        DB::transaction(function () use ($expense, $by) {
            $locked = Expense::query()->whereKey($expense->getKey())->lockForUpdate()->first();
            if ($locked === null || $locked->voided_at !== null) {
                throw new BooksException(__('This expense has already been undone.'));
            }
            // A trip's expense: only while the trip is open (its settlement is fixed); the trip row is locked as settling locks it
            if ($locked->trip_id !== null && \App\Business\Models\Trip::query()->whereKey($locked->trip_id)->lockForUpdate()->value('status') !== 'open') {
                throw new BooksException(__('This expense is part of a settled trip: it cannot be undone.'));
            }
            if ($locked->doc_id !== null && ($doc = \App\Business\Models\Doc::query()->find($locked->doc_id)) !== null) {
                $this->docs->void($doc, __('Expense undone'), $by, bySource: true);
            } elseif ($locked->entry_id !== null && ($entry = Entry::query()->find($locked->entry_id)) !== null) {
                $this->books->reverse($entry, null, $by);
            }
            $locked->forceFill(['voided_at' => now()])->save();
        });
    }

    /** Move money between two money accounts, or the owner's money in (to an account) or out (from one). */
    public function transfer(string $kind, ?Account $from, ?Account $to, int $amount, CarbonInterface|string $date, ?string $note = null, ?User $by = null): Transfer
    {
        if (! in_array($kind, Transfer::KINDS, true) || $amount <= 0) {
            throw new BooksException(__('A transfer needs an amount above zero.'));
        }
        [$from, $to] = match ($kind) {
            'owner_in' => [null, $to],
            'owner_out' => [$from, null],
            default => [$from, $to],
        };
        foreach (array_filter([$from, $to]) as $account) {
            if (! $account->is_money || Account::query()->whereKey($account->getKey())->doesntExist()) {
                throw new BooksException(__('Pay from or into a money account (cash or bank).'));
            }
        }
        if (($kind !== 'owner_in' && $from === null) || ($kind !== 'owner_out' && $to === null) || ($from !== null && $to !== null && $from->is($to))) {
            throw new BooksException(__('Pick two different accounts.'));
        }

        return DB::transaction(function () use ($kind, $from, $to, $amount, $date, $note, $by) {
            $transfer = new Transfer(['kind' => $kind, 'from_account_id' => $from?->getKey(), 'to_account_id' => $to?->getKey(), 'date' => Carbon::parse($date)->toDateString(), 'note' => $note !== null ? mb_substr($note, 0, 300) : null, 'created_by' => $by?->getKey() ?? auth()->id()]);
            $transfer->forceFill(['amount' => Num::toDecimal($amount, Num::MONEY)])->save();
            $label = match ($kind) {
                'owner_in' => __('Owner put money in'),
                'owner_out' => __('Owner took money out'),
                default => __('Moved from :from to :to', ['from' => $from?->name, 'to' => $to?->name]),
            };
            $entry = $this->books->post($date, $label.($note ? ': '.$note : ''), [
                ['account' => $to ?? 'owner', 'debit' => $amount],
                ['account' => $from ?? 'owner', 'credit' => $amount],
            ], 'transfer', $transfer->getKey(), $by);
            $transfer->forceFill(['entry_id' => $entry->getKey()])->save();

            return $transfer;
        });
    }

    public function voidTransfer(Transfer $transfer, ?User $by = null): void
    {
        DB::transaction(function () use ($transfer, $by) {
            $locked = Transfer::query()->whereKey($transfer->getKey())->lockForUpdate()->first();
            if ($locked === null || $locked->voided_at !== null) {
                throw new BooksException(__('This has already been undone.'));
            }
            if ($locked->entry_id !== null && ($entry = Entry::query()->find($locked->entry_id)) !== null) {
                $this->books->reverse($entry, null, $by);
            }
            $locked->forceFill(['voided_at' => now()])->save();
        });
    }

    /**
     * A receipt photo cleaned like the listing helper's (a JPEG), for the private disk under the shop's
     * folder. Undoing the expense keeps it: it stays with the record.
     */
    protected function cleanReceipt(UploadedFile $file): string
    {
        return app(ListingPhotos::class)->cleanUpload($file) ?? throw new BooksException(__('The receipt must be a photo (JPEG, PNG or WebP).'));
    }
}
