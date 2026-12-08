<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\Setting;
use App\Notifications\RefundDue;
use App\Notifications\RefundRecorded;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Payments are taken by card through BML Connect only.
 *
 * Statuses: unpaid → paid, or for a pre-order with a booking fee unpaid → deposit_paid → paid
 * (BookingFeeService). Older orders may carry other methods (cash on delivery, bank transfer);
 * admins can still mark those as paid.
 */
class PaymentService
{
    /**
     * Payment methods offered at checkout: card payment through BML only, once it is configured.
     * Until then checkout is closed.
     */
    /**
     * The ways to pay offered at checkout, in order: card (BML set up and switched on), bank
     * transfer and cash on delivery (when an admin switched them on, ManualPaymentService).
     *
     * @return array<string, string>
     */
    public function methods(): array
    {
        return array_filter([
            'bml' => ManualPaymentService::cardEnabled() && $this->bml()->enabled() ? __('Card payment (BML)') : null,
            ManualPaymentService::TRANSFER => ManualPaymentService::transferEnabled() ? __('Bank transfer') : null,
            ManualPaymentService::COD => ManualPaymentService::codEnabled() ? __('Cash on delivery') : null,
            // Pay later: only for business buyers an admin approved (CreditService)
            CreditService::METHOD => app(CreditService::class)->offered(auth()->user()) ? __('Pay later (business invoice)') : null,
        ]);
    }

    public static function methodLabel(?string $method): string
    {
        // BML card is the only payment method; older orders may still carry a
        // retired method name, which is shown as-is rather than mislabelled.
        return match ($method) {
            'bml', null, '' => __('Card payment (BML)'),
            'wallet' => __('Wallet (store credit)'),
            ManualPaymentService::TRANSFER => __('Bank transfer'),
            ManualPaymentService::COD => __('Cash on delivery'),
            CreditService::METHOD => __('Pay later (business invoice)'),
            default => ucfirst(str_replace('_', ' ', $method)),
        };
    }

    /**
     * The order waits for a card payment: unpaid and pending, or the balance of a booking-fee
     * pre-order whose stock has arrived (Order::awaitingPayment()).
     */
    public function canPayOnline(Order $order): bool
    {
        return $order->payment_method === 'bml'
            && $order->awaitingPayment()
            && $order->cardAmount() > 0 // nothing to pay is never sent to BML
            && ManualPaymentService::cardEnabled()
            && $this->bml()->enabled();
    }

    /**
     * Start a BML Connect payment for the order and return the page to send the customer to.
     */
    public function startBmlPayment(Order $order): string
    {
        // The browser that started the payment may be sent back to the order. Anyone else who
        // guesses the return URL is not.
        session()->put(self::returnSessionKey($order), true);

        $attempt = $order->paymentTransactions()->count() + 1;
        $localId = BmlConnect::localId($order->order_number.'P'.$attempt);

        $transaction = $order->paymentTransactions()->create([
            'gateway' => 'bml',
            'purpose' => BookingFeeService::nextPart($order), // a booking-fee order: the fee, then the balance
            'local_id' => $localId,
            'amount' => BmlConnect::toLaari($order->cardAmount()), // the total (or its part due now) less whatever the wallet paid
            'currency' => $this->bml()->currency(), // MVR; USD on BML's UAT (BmlConnect::currency())
        ]);

        $remote = $this->bml()->createTransaction([
            'amount' => $transaction->amount,
            'currency' => $transaction->currency,
            'localId' => $localId,
            'customerReference' => 'iruali '.$order->order_number,
            // A guest's code rides in the path (BML appends its own ?transactionId=...), so a guest who
            // finishes paying in another browser still gets back to the order
            'redirectUrl' => route('payments.bml.return', array_filter(['order' => $order, 'token' => $order->guest_token])),
            'webhook' => route('payments.bml.webhook'),
            'paymentPortalExperience' => $this->bml()->portalExperience(),
        ]);

        $transaction->update([
            'transaction_id' => $remote['id'],
            'state' => $remote['state'] ?? 'INITIATED',
            'payment_url' => $remote['url'],
            'response' => $remote,
        ]);

        return $remote['url'];
    }

    public static function returnSessionKey(Order $order): string
    {
        return 'bml_return.'.$order->getKey();
    }

    /**
     * The customer coming back from BML, or the account that owns the order. Not an id guess.
     */
    public function visitorMaySeeReturn(\Illuminate\Http\Request $request, Order $order): bool
    {
        if ($request->user() && (int) $order->user_id === (int) $request->user()->id) {
            return true;
        }

        $token = (string) ($request->route('token') ?? $request->query('token', ''));
        if ($order->guest_token && $token !== '' && hash_equals((string) $order->guest_token, $token)) {
            return true;
        }

        return (bool) $request->session()->get(self::returnSessionKey($order));
    }

    /**
     * Ask BML for the real state of a transaction and apply it. Safe to call any number of times.
     * A confirmed payment only counts when BML's amount, currency and reference match ours.
     */
    public function syncBml(PaymentTransaction $transaction): PaymentTransaction
    {
        $remote = $this->bml()->getTransaction($transaction->transaction_id);

        $matches = (int) ($remote['amount'] ?? -1) === $transaction->amount
            && strtoupper((string) ($remote['currency'] ?? '')) === $transaction->currency
            && (! isset($remote['localId']) || $remote['localId'] === $transaction->local_id);

        $state = strtoupper((string) ($remote['state'] ?? $transaction->state));
        if ($state === 'CONFIRMED' && ! $matches) {
            report(new \RuntimeException("BML transaction {$transaction->transaction_id} is confirmed but does not match order {$transaction->order_id}"));
            $state = 'MISMATCH';
        }

        // The customer's return and BML's webhook can arrive together: lock so the order is confirmed once.
        DB::transaction(function () use ($transaction, $state, $remote) {
            $locked = PaymentTransaction::whereKey($transaction->id)->lockForUpdate()->first();
            $order = Order::whereKey($locked->order_id)->lockForUpdate()->first();
            $wasMismatch = $locked->state === 'MISMATCH';
            $locked->update(['state' => $state, 'response' => $remote]);

            // BML took the money but it doesn't match this order (amount, currency or reference): the order
            // stays unpaid (and may be cancelled), so the customer is owed it back. Flagged once, and the team told.
            if ($state === 'MISMATCH' && ! $wasMismatch) {
                $paid = round(max(0, (int) ($remote['amount'] ?? 0)) / 100, 2);
                $currency = strtoupper((string) ($remote['currency'] ?? ''));
                if ($paid > 0) {
                    $this->flagRefund($order, $paid, 'BML payment did not match the order ('.$currency.' '.number_format($paid, 2).', transaction '.$locked->transaction_id.')');
                }
                \App\Support\TeamAlerts::send('refund_due', 'iruali: BML confirmed a payment that does not match order '.$order->order_number.' ('.$currency.' '.number_format($paid, 2).'). Check it in the BML portal and refund it.', route('admin.orders.show', $order));

                return;
            }

            if ($state !== 'CONFIRMED' || $locked->confirmed_at) {
                return;
            }
            $locked->update(['confirmed_at' => now()]);
            $amount = $locked->amount / 100;

            if ($order->status === 'cancelled') {
                // Paid after the order was cancelled (its stock is already released): the money goes back.
                $this->flagRefund($order, $amount, 'Paid after the order was cancelled');
            } elseif ($order->payment_status === 'paid' || ($locked->purpose === 'deposit' && $order->payment_status === 'deposit_paid')) {
                // A second successful payment for the same order (or for the same booking fee).
                $locked->update(['state' => 'DUPLICATE']);
                $this->flagRefund($order, $amount, 'Paid twice');
            } else {
                // Paid by card from a payment link on a cash or pay-later order: it is a card order now
                if ($order->payment_method !== 'bml') {
                    \App\Support\Audit::record('payment.method_switched', $order, ['from' => $order->payment_method, 'to' => 'bml', 'by' => 'card payment', 'order_number' => $order->order_number]);
                    $order->forceFill(['payment_method' => 'bml'])->save();
                }
                $this->confirm($order);
            }
        });

        $transaction->refresh();

        return $transaction;
    }

    protected function bml(): BmlConnect
    {
        return app(BmlConnect::class);
    }

    /**
     * Record that the customer is owed money and tell the admins. Adds to any refund already due.
     */
    public function flagRefund(Order $order, float $amount, string $reason): void
    {
        DB::transaction(function () use ($order, $amount, $reason) {
            // Read again under a lock: two refunds flagged at the same moment (two disputes on one order)
            // must both count
            $locked = Order::whereKey($order->id)->lockForUpdate()->first(['refund_status', 'refund_amount', 'refund_reference', 'refunded_at']);
            $previous = ['status' => $locked?->refund_status, 'amount' => (float) $locked?->refund_amount, 'reference' => $locked?->refund_reference];
            $due = $locked?->refund_status === 'due' ? (float) $locked->refund_amount : 0;
            $order->forceFill([
                'refund_status' => 'due',
                'refund_amount' => round($due + $amount, 2),
                'refund_reason' => $reason,
                // A new amount needs approving again (RefundApproval): an approval covered the amount it saw
                'refund_approved_at' => null,
                'refund_approved_by' => null,
            ])->save();
            // One row per refund (the order's columns are only the summary of what is due now, or was sent
            // last): a refund already sent stays on record when a new one is flagged
            \App\Models\Refund::create(['order_id' => $order->id, 'amount' => round($amount, 2), 'reason' => \Illuminate\Support\Str::limit($reason, 250, ''), 'status' => \App\Models\Refund::DUE]);
            \App\Support\Audit::record('refund.flagged', $order, ['amount' => $amount, 'total_due' => $order->refund_amount, 'reason' => $reason, 'order_number' => $order->order_number, 'previous' => $previous]);
        });
        \App\Support\TeamAlerts::send('refund_due', 'iruali: refund due '.\App\Support\Money::format($amount).' on '.$order->order_number.' ('.$reason.').', route('admin.orders.show', $order));

        DB::afterCommit(function () use ($order) {
            try {
                if ($email = trim((string) Setting::get('contact_email'))) {
                    Notification::route('mail', $email)->notify(new RefundDue($order->fresh()));
                }
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    /**
     * The refund has been sent (BML portal or bank transfer): record the reference and tell the customer.
     */
    public function markRefunded(Order $order, string $reference, ?float $amountSeen = null): bool
    {
        if ($order->refund_status !== 'due') {
            return false;
        }

        // From "due" in one statement: recorded once, whatever is clicked twice. With the amount the admin
        // saw (and sent), only while that is still what is due: a refund added since (another shop's
        // dispute) is not closed under a reference that never paid it
        // One transaction under the order's lock (flagRefund() takes the same): a refund flagged at the
        // same moment is either part of what is closed here or stays due, never marked sent by mistake
        $changes = [];
        $done = DB::transaction(function () use ($order, $reference, $amountSeen, &$changes) {
            Order::whereKey($order->id)->lockForUpdate()->first(['id']);
            $changes = ['refund_status' => 'refunded', 'refund_reference' => $reference, 'refunded_at' => now()];
            $query = Order::whereKey($order->id)->where('refund_status', 'due');
            if ($amountSeen !== null) {
                $query->where('refund_amount', round($amountSeen, 2));
            }
            if ($query->update($changes) === 0) {
                return false;
            }
            // The amount closed, as it was in the row that changed (not as this model was loaded)
            $changes['refund_amount'] = $amountSeen !== null ? round($amountSeen, 2) : (float) Order::whereKey($order->id)->value('refund_amount');
            $order->forceFill($changes)->syncOriginal();
            // Every refund due on the order was sent together, under this reference
            \App\Models\Refund::where('order_id', $order->id)->where('status', \App\Models\Refund::DUE)->update([
                'status' => \App\Models\Refund::REFUNDED,
                'reference' => $reference,
                'method' => str_starts_with($reference, 'WALLET-') ? 'wallet' : ($order->payment_method === 'bml' ? 'card' : 'bank'),
                'approved_by' => $order->getAttribute('refund_approved_by'),
                'approved_at' => $order->getAttribute('refund_approved_at'),
                'recorded_by' => auth()->id(),
                'refunded_at' => $changes['refunded_at'],
            ]);

            return true;
        });
        if (! $done) {
            return false;
        }
        \App\Support\Audit::record('refund.recorded', $order, ['amount' => $order->refund_amount, 'reference' => $reference, 'order_number' => $order->order_number]);

        app(OrderNotifier::class)->sendToCustomer($order, new RefundRecorded($order));

        return true;
    }

    /**
     * A payment for the order is confirmed (BML, an admin, the wallet). A booking-fee pre-order is
     * paid in two parts: while its fee is unpaid this confirms the fee (BookingFeeService::feePaid()),
     * after that the balance, which makes it paid like any other order. The part is the one the
     * caller saw ($order->payment_status), so two confirmations of the fee never count as the balance.
     */
    public function confirm(Order $order): void
    {
        if ($order->hasBookingFee() && ! in_array($order->payment_status, ['deposit_paid', 'paid'], true)) {
            // A card order waiting for its booking fee is announced now; feePaid() tells the customer and shops
            app(OrderNotifier::class)->placedOnce($order, customer: false, shops: false);
            app(BookingFeeService::class)->feePaid($order);

            return;
        }

        // Once only, even when two confirmations race: a second one changes no row and does nothing
        $paidAt = now();
        $from = $order->hasBookingFee() ? ['deposit_paid'] : null;
        $query = Order::whereKey($order->id)->where('payment_status', '!=', 'paid');
        if ($from !== null) {
            $query->whereIn('payment_status', $from); // the balance: only after the booking fee
        }
        if ($query->update(['payment_status' => 'paid', 'paid_at' => $paidAt]) === 0) {
            return;
        }
        $order->forceFill(['payment_status' => 'paid', 'paid_at' => $paidAt])->syncOriginal();
        // Pre-order units already on the shelf go to this order now that it is paid (once committed)
        DB::afterCommit(fn () => app(PreorderService::class)->allocateShelfStock($order));
        FunnelService::orderPaid($order);
        app(GstService::class)->orderPaid($order); // each shop's invoice number, once the payment is committed
        \App\Events\OrderPaid::dispatch((int) $order->id); // heard once committed (Business tools books its online sales)

        app(OrderService::class)->awardRewards($order->fresh());
        app(GiftCardService::class)->issueForOrder($order); // a paid gift-card order sends the card
        // A travel eSIM order: the eSIM is bought from eSIM Access now. Nobody packs it, so no shop is
        // told, and the customer hears "payment received" and then "your eSIM is ready"
        if ($order->isEsimOrder()) {
            app(OrderNotifier::class)->placedOnce($order, customer: false, shops: false);
            app(\App\Services\Esim\EsimProvisioner::class)->paid($order);
        }
        // A card order is announced only now that it is paid: its "we have your order" message is the
        // confirmation (one SMS, not two). An order announced earlier gets "payment received".
        if (app(OrderNotifier::class)->placedOnce($order)) {
            \App\Support\Webhooks::order('order.paid', $order);
        } else {
            app(OrderNotifier::class)->paymentUpdated($order);
        }
        if ($order->hasBookingFee()) {
            app(BookingFeeService::class)->tellShops($order, 'balance'); // the shop holds the item: send it now
        } elseif ($order->confirm_first) {
            app(BookingFeeService::class)->tellShops($order, 'confirmed'); // paid once the shop confirmed: order the item now
        }
    }

    public static function statusLabel(?string $status): string
    {
        return PaymentStatus::labelFor($status);
    }

    public static function statusBadge(?string $status): string
    {
        return PaymentStatus::badgeFor($status);
    }
}
