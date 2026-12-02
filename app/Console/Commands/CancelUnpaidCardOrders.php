<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Services\OrderService;
use App\Services\PaymentService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Card orders hold stock from the moment they are placed. If the customer never pays,
 * cancel the order (which puts the stock back) — after asking BML one last time. A pre-order
 * paid once the shop confirms waits until its payment is due (PreorderConfirmService).
 */
class CancelUnpaidCardOrders extends Command
{
    protected $signature = 'orders:cancel-unpaid-card {--hours=24 : Cancel card orders still unpaid after this many hours}';

    protected $description = 'Cancel card-payment orders that were never paid and release their stock';

    public function handle(PaymentService $payments, OrderService $orders): int
    {
        $cutoff = now()->subHours(max(1, (int) $this->option('hours')));
        $cancelled = 0;

        \App\Support\PayLink::withoutLiveLink(\App\Services\PreorderConfirmService::exceptUntilDue(Order::where('payment_method', 'bml')
            ->whereNotIn('payment_status', ['paid', 'deposit_paid']) // a booking fee paid: its balance waits for the stock
            ->where('status', 'pending')
            // A travel eSIM holds no stock and is never paid later (a new try makes a new order), so one left
            // unpaid at the bank's page is cleared after an hour instead of sitting as "Pending" for a day
            ->where(fn ($q) => $q->where('created_at', '<', $cutoff)
                ->orWhere(fn ($e) => $e->whereHas('esim')->where('created_at', '<', now()->subHour())))))
            ->with('paymentTransactions')
            // By id, not by page: each order cancelled drops out of the filter, which would skip the next page's
            ->lazyById(200)->each(function (Order $order) use ($payments, $orders, &$cancelled) {
                // A payment made with other BML keys (PaymentTransaction::UNREADABLE) cannot be asked about
                foreach ($order->paymentTransactions->whereNotNull('transaction_id')->where('state', '!==', \App\Models\PaymentTransaction::UNREADABLE) as $transaction) {
                    try {
                        $payments->syncBml($transaction);
                    } catch (Throwable $e) {
                        // BML refusing the key is said once a day by payments:reconcile-bml, not for every order every hour
                        if (! \App\Services\BmlConnect::wasRefused($e)) {
                            report($e);
                        }
                        // Can't be sure it's unpaid: try again next run. Not for ever: after three days of
                        // BML not answering for it (a test-key transaction after the switch to live keys)
                        // the stock is released; a payment that does arrive later is refunded
                        // (PaymentService::syncBml(), "Paid after the order was cancelled")
                        if ($order->created_at->isAfter(now()->subDays(3))) {
                            return;
                        }
                    }
                }

                if (! in_array($order->fresh()->payment_status, ['paid', 'deposit_paid'], true) && $orders->updateOrderStatus($order->fresh(), 'cancelled')) {
                    $cancelled++;
                }
            });

        $this->info("Cancelled {$cancelled} unpaid card order(s).");

        return self::SUCCESS;
    }
}
