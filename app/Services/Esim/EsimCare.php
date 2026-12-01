<?php

namespace App\Services\Esim;

use App\Models\EsimOrder;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\EsimRunningLow;
use App\Services\OrderService;
use App\Support\Audit;
use App\Support\TeamAlerts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Looking after an eSIM once it is sold (docs/ESIM_PLAN.md, step 3): how it is doing at eSIM Access
 * (installed, data used, when it ends), a reminder when the data or the days are nearly gone,
 * cancelling one that was never installed for a refund, and watching iruali's balance there.
 *
 * eSIM Access's own figures for data used are a few hours behind, so are these.
 */
class EsimCare
{
    /** A reminder goes out when this much data is left, or less */
    public const LOW_DATA_BYTES = 104857600; // 100 MB

    public function __construct(protected EsimAccessClient $client) {}

    /**
     * Read the eSIM again from eSIM Access, at most every $minutes (0: now). Never throws: on a
     * failure the figures stay as they were.
     */
    public function refresh(EsimOrder $esim, int $minutes = 15): EsimOrder
    {
        if ($esim->isTopUp() || ! $esim->esim_tran_no || $esim->status !== EsimOrder::READY) {
            return $esim;
        }
        if ($minutes > 0 && $esim->usage_checked_at && $esim->usage_checked_at->gt(now()->subMinutes($minutes))) {
            return $esim;
        }

        try {
            $profile = $this->client->profile($esim->esim_tran_no);
        } catch (EsimAccessException $e) {
            return $esim;
        }
        if (! $profile) {
            return $esim;
        }

        $started = in_array((string) ($profile['esimStatus'] ?? ''), ['IN_USE', 'USED_UP', 'USED_EXPIRED', 'SUSPENDED'], true);
        $expiry = filled($profile['expiredTime'] ?? null) ? rescue(fn () => Carbon::parse((string) $profile['expiredTime']), null, false) : null;
        $esim->forceFill([
            'esim_status' => mb_substr((string) ($profile['esimStatus'] ?? ''), 0, 30) ?: null,
            'smdp_status' => mb_substr((string) ($profile['smdpStatus'] ?? ''), 0, 30) ?: null,
            'total_volume' => isset($profile['totalVolume']) ? max(0, (int) $profile['totalVolume']) : $esim->total_volume,
            'data_used' => isset($profile['orderUsage']) ? max(0, (int) $profile['orderUsage']) : $esim->data_used,
            // Before the plan starts, expiredTime is the day to install it by; after, when the plan ends
            'plan_expires_at' => $started ? ($expiry ?? $esim->plan_expires_at) : $esim->plan_expires_at,
            'expires_at' => $started ? $esim->expires_at : ($expiry ?? $esim->expires_at),
            'usage_checked_at' => now(),
        ])->save();

        $this->remind($esim);

        return $esim;
    }

    /** Tell the customer once when the data is nearly gone, and once when a day is left. */
    public function remind(EsimOrder $esim): void
    {
        if ($esim->status !== EsimOrder::READY || $esim->isOver() || ! in_array($esim->esim_status, ['IN_USE', 'USED_UP'], true) || ! $esim->order) {
            return;
        }
        $lowData = $esim->low_data_notified_at === null && $esim->remainingBytes() <= self::LOW_DATA_BYTES;
        $lowDays = $esim->expiry_notified_at === null && $esim->plan_expires_at !== null && $esim->plan_expires_at->lte(now()->addDay());
        if (! $lowData && ! $lowDays) {
            return;
        }
        // Claimed first, so two checks at once send one message
        $column = $lowData ? 'low_data_notified_at' : 'expiry_notified_at';
        if (EsimOrder::whereKey($esim->id)->whereNull($column)->update([$column => now()]) === 0) {
            return;
        }
        $esim->forceFill([$column => now()])->syncOriginal();
        app(EsimProvisioner::class)->tell($esim->order, new EsimRunningLow($esim, $lowData ? 'data' : 'days'));
    }

    /**
     * Cancel an eSIM that was never installed: checked with eSIM Access now, cancelled there (its
     * cost returns to iruali's balance), then the order is cancelled, which raises the customer's
     * refund and tells them. Returns why it could not be done, or null when it was.
     */
    public function cancelUnused(EsimOrder $esim, ?User $by = null): ?string
    {
        $lock = Cache::lock('esim.cancel.'.$esim->id, 60);
        if (! $lock->get()) {
            return __('This eSIM is being cancelled already.');
        }

        try {
            $esim->refresh();
            if ($esim->isTopUp() || $esim->status !== EsimOrder::READY || ! $esim->esim_tran_no) {
                return __('This eSIM cannot be cancelled.');
            }
            $this->refresh($esim, 0);
            if (! $esim->looksUnused()) {
                return __('This eSIM has been installed or used, so it cannot be cancelled or refunded.');
            }
            try {
                $this->client->cancel($esim->esim_tran_no);
            } catch (EsimAccessException $e) {
                return __('The eSIM could not be cancelled right now. Please try again in a few minutes.');
            }

            $esim->forceFill(['status' => EsimOrder::CANCELLED, 'esim_status' => 'CANCEL', 'cancelled_at' => now(), 'activation_code' => null, 'qr_code_url' => null])->save();
            Cache::forget('esim.balance');
            if ($esim->order) {
                Audit::record('esim.cancelled', $esim->order, ['order_number' => $esim->order->order_number, 'plan' => $esim->package_name, 'by' => $by?->id]);
                try {
                    // A finished eSIM order is cancelled only this way (OrderService::canTransition())
                    app(OrderService::class)->updateOrderStatus($esim->order->fresh(), 'cancelled');
                } catch (Throwable $e) {
                    report($e);
                }
            }

            return null;
        } finally {
            $lock->release();
        }
    }

    /** iruali's prepaid balance at eSIM Access in US dollars (asked at most once a minute); null when it cannot be read. */
    public function balance(): ?float
    {
        try {
            return (float) Cache::remember('esim.balance', 60, fn () => $this->client->balance());
        } catch (EsimAccessException $e) {
            return null;
        }
    }

    /** Below this many US dollars the team is told (Admin → Travel eSIMs). */
    public static function lowBalance(): float
    {
        $saved = Setting::get('esim_low_balance');

        return $saved === null || $saved === '' ? 10.0 : max(0, (float) $saved);
    }

    /** After a sale, and each time the plans are read: an alert when the balance is low, once in 12 hours. */
    public function watchBalance(): void
    {
        Cache::forget('esim.balance');
        $balance = $this->balance();
        if ($balance !== null && $balance < self::lowBalance() && Cache::add('esim.low_balance_alerted', true, now()->addHours(12))) {
            TeamAlerts::send('payment_error', 'iruali: the eSIM Access balance is low (USD '.number_format($balance, 2).'). Top it up: eSIMs cannot be sold without it.', route('admin.esim'));
        }
    }
}
