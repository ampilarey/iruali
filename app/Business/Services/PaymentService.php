<?php

namespace App\Business\Services;

use App\Business\Models\Account;
use App\Business\Models\Doc;
use App\Business\Models\Party;
use App\Business\Models\Payment;
use App\Business\Models\PaymentDoc;
use App\Business\Support\Num;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Paying suppliers and getting paid by customers (docs/BUSINESS_TOOLS_BUILD.md, parts 4 and 5). A
 * payment is booked against the person, then shared over their open documents, oldest first (or the
 * ones picked first); what is left stays as credit and pays the next document they get.
 */
class PaymentService
{
    public function __construct(protected Books $books) {}

    /**
     * @param  string  $direction  out: to a supplier; in: from a customer
     * @param  list<int>  $docIds  documents to pay first, in this order
     * @param  string|null  $against  an account the person is owed in other than for documents (shares_owed,
     *                                wages_owed): such a payment pays no document
     */
    public function record(Party $party, string $direction, int $amount, CarbonInterface|string $date, Account $account, string $method = 'cash', ?string $reference = null, ?string $note = null, array $docIds = [], ?User $by = null, ?string $against = null): Payment
    {
        if (! in_array($direction, ['in', 'out'], true)) {
            throw new BooksException('A payment is in or out.');
        }
        if ($amount <= 0) {
            throw new BooksException(__('A payment needs an amount above zero.'));
        }
        if (! $account->is_money || Account::query()->whereKey($account->getKey())->doesntExist()) {
            throw new BooksException(__('Pay from or into a money account (cash or bank).'));
        }
        if ($against !== null && ! in_array($against, ['shares_owed', 'wages_owed'], true)) {
            throw new BooksException('A payment is against documents, shares owed or wages owed.');
        }

        return DB::transaction(function () use ($party, $direction, $amount, $date, $account, $method, $reference, $note, $docIds, $by, $against) {
            $payment = Payment::query()->create([
                'party_id' => $party->getKey(),
                'direction' => $direction,
                'against' => $against,
                'amount' => Num::toDecimal($amount, Num::MONEY),
                'date' => Carbon::parse($date)->toDateString(),
                'account_id' => $account->getKey(),
                'method' => in_array($method, Payment::METHODS, true) ? $method : 'other',
                'reference' => $reference !== null ? mb_substr($reference, 0, 60) : null,
                'note' => $note !== null ? mb_substr($note, 0, 300) : null,
                'created_by' => $by?->getKey() ?? auth()->id(),
            ]);
            $label = $direction === 'out' ? __('Paid :name', ['name' => $party->name]) : __('Received from :name', ['name' => $party->name]);
            $side = $against ?? ($direction === 'out' ? 'payable' : 'receivable');
            $lines = $direction === 'out'
                ? [['account' => $side, 'party' => $party, 'debit' => $amount], ['account' => $account, 'credit' => $amount]]
                : [['account' => $account, 'debit' => $amount], ['account' => $side, 'party' => $party, 'credit' => $amount]];
            $entry = $this->books->post($date, $label.($reference ? ' ('.$reference.')' : ''), $lines, 'payment', $payment->getKey(), $by);
            $payment->forceFill(['entry_id' => $entry->getKey()])->save();
            if ($against === null) {
                $this->applyCredit($party, $direction, $docIds);
            }
            // A linked business is asked to confirm it (part 12)
            app(ConnectionService::class)->sentPayment($payment);

            return $payment->refresh();
        });
    }

    /** Undo a payment: its entry is reversed and the documents it paid are open again. */
    public function void(Payment $payment, ?User $by = null): void
    {
        DB::transaction(function () use ($payment, $by) {
            $locked = Payment::query()->whereKey($payment->getKey())->lockForUpdate()->first();
            if ($locked === null || $locked->voided_at !== null) {
                throw new BooksException(__('This payment has already been undone.'));
            }
            if ($locked->entry_id !== null && ($entry = \App\Business\Models\Entry::query()->find($locked->entry_id)) !== null) {
                $this->books->reverse($entry, __('Undone: :entry', ['entry' => $entry->description]), $by);
            }
            foreach ($locked->docs()->get() as $share) {
                $this->changePaid((int) $share->doc_id, -Num::toInt((string) $share->amount, Num::MONEY));
                $share->delete();
            }
            $locked->forceFill(['voided_at' => now()])->save();
            if ($locked->against === null && ($party = Party::query()->find($locked->party_id)) !== null) {
                $this->applyCredit($party, $locked->direction);
            }
        });
        app(ConnectionService::class)->withdrawn($payment); // part 12: a linked shop can no longer confirm it (never fails the void)
    }

    /**
     * Share what the person has paid and not yet used over their open documents: the ones named first,
     * then oldest first. Called after every payment, document and undo.
     *
     * @param  list<int>  $docIds
     */
    public function applyCredit(Party $party, string $direction, array $docIds = []): void
    {
        $kind = $direction === 'out' ? 'purchase' : 'sale';
        DB::transaction(function () use ($party, $direction, $kind, $docIds) {
            $payments = Payment::query()->where('party_id', $party->getKey())->where('direction', $direction)->whereNull('voided_at')->whereNull('against')
                ->orderBy('date')->orderBy('id')->lockForUpdate()->get();
            $docs = Doc::query()->where('party_id', $party->getKey())->where('kind', $kind)->where('status', 'posted')
                ->orderBy('date')->orderBy('id')->lockForUpdate()->get()
                ->sortBy(fn (Doc $doc) => [($i = array_search($doc->getKey(), $docIds, true)) === false ? PHP_INT_MAX : $i, $doc->date->timestamp, $doc->getKey()])
                ->values();
            foreach ($payments as $payment) {
                $left = $payment->amountLaari() - $this->used($payment);
                foreach ($docs as $doc) {
                    if ($left <= 0) {
                        break;
                    }
                    $open = $doc->openLaari();
                    if ($open <= 0) {
                        continue;
                    }
                    $share = min($open, $left);
                    $row = PaymentDoc::query()->firstOrNew(['payment_id' => $payment->getKey(), 'doc_id' => $doc->getKey()]);
                    $row->amount = Num::toDecimal(Num::toInt((string) ($row->amount ?? '0'), Num::MONEY) + $share, Num::MONEY);
                    $row->save();
                    $doc->forceFill(['paid' => Num::toDecimal(Num::toInt((string) $doc->paid, Num::MONEY) + $share, Num::MONEY)])->save();
                    $left -= $share;
                }
            }
        });
    }

    /** What a payment has paid of documents so far, in laari. */
    public function used(Payment $payment): int
    {
        return Num::toInt((string) (PaymentDoc::query()->where('payment_id', $payment->getKey())->toBase()->selectRaw('COALESCE(SUM(amount), 0) AS a')->value('a') ?? '0'), Num::MONEY);
    }

    /** A document's paid amount moved by laari (from DocService when a document is voided, and on undo). */
    public function changePaid(int $docId, int $laari): void
    {
        $doc = Doc::query()->whereKey($docId)->lockForUpdate()->first();
        if ($doc !== null) {
            $doc->forceFill(['paid' => Num::toDecimal(max(0, Num::toInt((string) $doc->paid, Num::MONEY) + $laari), Num::MONEY)])->save();
        }
    }
}
