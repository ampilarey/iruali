<?php

namespace App\Console\Commands;

use App\Models\PaymentTransaction;
use App\Services\BmlConnect;
use App\Services\PaymentService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Every 5 minutes: ask BML about card payments that are still open (not confirmed, not failed), so a
 * payment is recorded even when both the customer's return and BML's webhook were lost. Payments
 * from the last 3 days, a few minutes old (the webhook usually comes first). A payment that turns out
 * confirmed for an order that was cancelled meanwhile is flagged as a refund due (PaymentService::
 * syncBml), which alerts the team.
 */
class ReconcileBmlPayments extends Command
{
    protected $signature = 'payments:reconcile-bml {--days=3 : How far back to look}';

    protected $description = 'Check open BML card payments with BML and record the ones that went through';

    public function handle(PaymentService $payments, BmlConnect $bml): int
    {
        if (! $bml->enabled()) {
            $this->line('BML is not set up; nothing to check.');

            return self::SUCCESS;
        }

        $checked = $confirmed = $read = 0;
        $refused = [];
        PaymentTransaction::where('gateway', 'bml')
            ->whereNotNull('transaction_id')
            ->whereNull('confirmed_at')
            ->where(fn ($q) => $q->whereNull('state')->orWhereNotIn('state', array_merge(PaymentTransaction::FINAL_FAILED, ['CONFIRMED', 'MISMATCH', 'DUPLICATE', PaymentTransaction::UNREADABLE])))
            ->where('created_at', '>=', now()->subDays(max(1, (int) $this->option('days'))))
            ->where('created_at', '<=', now()->subMinutes(3))
            ->orderBy('id')
            ->limit(200)
            ->each(function (PaymentTransaction $transaction) use ($payments, &$checked, &$confirmed, &$read, &$refused) {
                $checked++;
                try {
                    if ($payments->syncBml($transaction)->confirmed_at) {
                        $confirmed++;
                    }
                    $read++;
                } catch (Throwable $e) {
                    if (BmlConnect::wasRefused($e)) {
                        $refused[] = $transaction; // judged together below, not one error each
                    } else {
                        report($e);
                    }
                }
            });

        // BML would not let the key read some payments. If it reads others (or accepts the key at all), those were
        // made with other keys, such as the test keys before going live: they are set aside for good, quietly.
        // If it reads nothing, the key itself may be wrong and customers may be unable to pay: said once per run.
        if ($refused !== []) {
            if ($read > 0 || $bml->keyAccepted()) {
                PaymentTransaction::whereKey(collect($refused)->pluck('id'))->update(['state' => PaymentTransaction::UNREADABLE]);
                \Illuminate\Support\Facades\Log::info('BML payments set aside: made with other API keys', ['transactions' => collect($refused)->pluck('transaction_id')->all()]);
                $this->line(count($refused).' payment(s) made with other BML keys set aside.');
            } elseif (\Illuminate\Support\Facades\Cache::add('bml.key_refused_reported', 1, now()->addDay())) {
                // Once a day, not every five minutes: the key stays refused until someone puts the right one in
                report(new \RuntimeException('BML refused the API key (HTTP 401) for all '.count($refused).' open card payment(s). Check BML_API_KEY and BML_ENVIRONMENT on the server.'));
            }
        }

        $this->info("Checked {$checked} open card payment(s); {$confirmed} went through.");

        return self::SUCCESS;
    }
}
