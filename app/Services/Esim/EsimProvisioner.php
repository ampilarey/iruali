<?php

namespace App\Services\Esim;

use App\Models\EsimOrder;
use App\Models\EsimPackage;
use App\Models\Order;
use App\Notifications\EsimFailed;
use App\Notifications\EsimReady;
use App\Services\OrderNotifier;
use App\Services\OrderService;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Buys the eSIM from eSIM Access once its order is paid, and fetches it when it is ready (usually
 * within 30 seconds). Each call does the next step and is safe to repeat: the same reference is
 * sent every time, so nothing is bought twice. Called by the queued job, by the order page while the
 * customer waits, and every minute for any that are still open (esim:provision).
 *
 * If the eSIM cannot be issued (no balance, the plan is gone, its price rose past what the
 * customer paid, or nothing after half an hour), the order is cancelled, which raises the refund
 * and tells the customer, and the team is alerted.
 */
class EsimProvisioner
{
    /** After this many minutes without an eSIM, the order is given up and refunded */
    public const GIVE_UP_MINUTES = 30;

    public function __construct(protected EsimAccessClient $client) {}

    /** The order was paid: the eSIM is to be bought. */
    public function paid(Order $order): void
    {
        $esim = $order->esim;
        if (! $esim || $esim->status !== EsimOrder::AWAITING_PAYMENT) {
            return;
        }
        $esim->forceFill(['status' => EsimOrder::ORDERING])->save();
        try {
            app(EsimAccount::class)->forPaidOrder($order); // bought without signing in: an account to come back to
        } catch (Throwable $e) {
            report($e); // the eSIM matters more than the account
        }
        \App\Jobs\ProvisionEsim::dispatch($esim->id)->afterCommit();
    }

    /** Do the next step. Returns the eSIM order as it is now. */
    public function advance(EsimOrder $esim): EsimOrder
    {
        $lock = Cache::lock('esim.provision.'.$esim->id, 60);
        if (! $lock->get()) {
            return $esim->refresh();
        }

        try {
            $esim->refresh();
            if ($esim->status !== EsimOrder::ORDERING) {
                return $esim;
            }
            $esim->forceFill(['attempts' => $esim->attempts + 1])->save();

            if ($esim->isTopUp()) {
                $this->topUp($esim);

                return $esim;
            }
            if (! $esim->provider_order_no && ! $this->placeOrder($esim)) {
                return $esim;
            }
            $this->fetchProfile($esim);
        } catch (Throwable $e) {
            report($e);
        } finally {
            $lock->release();
        }

        return $esim->refresh();
    }

    /**
     * A paid top-up: the plan is added to the eSIM it is for, in one call (the same reference each
     * time, so it is never added twice).
     */
    protected function topUp(EsimOrder $esim): void
    {
        $parent = $esim->parent;
        if (! $parent || ! $parent->esim_tran_no) {
            $this->fail($esim, 'The eSIM this top-up is for is no longer there.');

            return;
        }
        try {
            $result = $this->client->topUp($parent->esim_tran_no, $esim->package_code, $esim->transaction_id, $esim->cost_units);
        } catch (EsimAccessException $e) {
            if ($e->is(EsimAccessException::INSUFFICIENT_BALANCE)) {
                $this->fail($esim, 'The eSIM Access balance is too low. Top it up: no eSIM can be sold until then.');
            } elseif ($e->is(...EsimAccessException::PRICE_CHANGED) || $e->is('200002', '200009', EsimAccessException::OUT_OF_PROFILES, '310241', '310243')) {
                $this->fail($esim, 'eSIM Access refused the top-up: '.$e->getMessage());
            } else {
                $this->giveUpIfLate($esim, 'eSIM Access did not take the top-up: '.$e->getMessage());
            }

            return;
        }

        $esim->forceFill(['status' => EsimOrder::READY, 'issued_at' => now(), 'ordered_at' => now(), 'failure' => null])->save();
        $parent->forceFill([
            'total_volume' => isset($result['totalVolume']) ? (int) $result['totalVolume'] : $parent->totalBytes() + $esim->volume,
            'data_used' => isset($result['orderUsage']) ? (int) $result['orderUsage'] : $parent->data_used,
            'plan_expires_at' => filled($result['expiredTime'] ?? null) ? rescue(fn () => \Illuminate\Support\Carbon::parse((string) $result['expiredTime']), $parent->plan_expires_at, false) : $parent->plan_expires_at,
            // More data, more days: the customer may be reminded again when these run low
            'low_data_notified_at' => null, 'expiry_notified_at' => null,
            'esim_status' => $parent->esim_status === 'USED_UP' ? 'IN_USE' : $parent->esim_status,
        ])->save();

        $this->complete($esim);
    }

    /** False when the order was not placed (it failed for good, or is tried again later). */
    protected function placeOrder(EsimOrder $esim): bool
    {
        try {
            $days = $esim->period_num ? (int) $esim->period_num : null;
            // cost_units is the whole cost: for a day pass, one day's price times the days
            $orderNo = $this->client->order($esim->transaction_id, $esim->slug ?: $esim->package_code, $days ? intdiv((int) $esim->cost_units, $days) : (int) $esim->cost_units, $days);
        } catch (EsimAccessException $e) {
            if ($days && $e->is(...EsimAccessException::PRICE_CHANGED)) {
                // Not bought again at another price: the day's price times the days is all iruali offers to pay
                $this->fail($esim, 'eSIM Access refused the price of this day-pass plan ('.$days.' days at the listed daily price). Nothing was bought.');

                return false;
            }
            if ($e->is(...EsimAccessException::PRICE_CHANGED)) {
                return $this->repriced($esim);
            }
            if ($e->is(EsimAccessException::INSUFFICIENT_BALANCE)) {
                $this->fail($esim, 'The eSIM Access balance is too low. Top it up: no eSIM can be sold until then.');

                return false;
            }
            if ($e->is(EsimAccessException::OUT_OF_PROFILES, '310241', '310243')) {
                $this->fail($esim, 'eSIM Access no longer has this plan ('.$e->getMessage().').');

                return false;
            }
            // Busy, unreachable or something else: tried again, until the time is up
            $this->giveUpIfLate($esim, 'eSIM Access did not take the order: '.$e->getMessage());

            return false;
        }

        $esim->forceFill(['provider_order_no' => $orderNo, 'ordered_at' => now()])->save();

        return true;
    }

    /**
     * eSIM Access refused the price: the plan costs something else now. If today's cost is still no
     * more than the customer paid, it is bought at the new cost; otherwise the order fails.
     */
    protected function repriced(EsimOrder $esim): bool
    {
        try {
            $current = collect($this->client->packages($esim->slug ? ['slug' => $esim->slug] : ['packageCode' => $esim->package_code]))
                ->first(fn (array $p) => (string) ($p['packageCode'] ?? '') === $esim->package_code || ($esim->slug && (string) ($p['slug'] ?? '') === $esim->slug));
        } catch (EsimAccessException $e) {
            $this->giveUpIfLate($esim, 'The plan\'s new price could not be read: '.$e->getMessage());

            return false;
        }
        $units = (int) ($current['price'] ?? 0);
        $cost = round($units / 10000 * EsimPricing::usdRate(), 2);
        if ($units <= 0) {
            $this->fail($esim, 'The plan is no longer offered.');

            return false;
        }
        if ($units === $esim->cost_units) {
            $this->fail($esim, 'eSIM Access refused the price although it has not changed.');

            return false;
        }
        if ($cost > (float) $esim->price) {
            $this->fail($esim, 'The plan\'s wholesale price rose to USD '.number_format($units / 10000, 2).', more than the customer paid.');

            return false;
        }
        $esim->forceFill(['cost_units' => $units, 'cost' => $cost, 'usd_rate' => EsimPricing::usdRate()])->save();
        EsimPackage::where('package_code', $esim->package_code)->update(['price' => $units]);

        // Not placed in this call: the next one sends the new price
        return false;
    }

    protected function fetchProfile(EsimOrder $esim): void
    {
        try {
            $profiles = $this->client->profiles((string) $esim->provider_order_no);
        } catch (EsimAccessException $e) {
            if (! $e->is(EsimAccessException::NOT_READY)) {
                report($e);
            }
            $this->giveUpIfLate($esim, 'eSIM Access took the order ('.$esim->provider_order_no.') but sent no eSIM: '.$e->getMessage());

            return;
        }
        $profile = collect($profiles)->first(fn (array $p) => filled($p['ac'] ?? null));
        if (! $profile) {
            $this->giveUpIfLate($esim, 'eSIM Access took the order ('.$esim->provider_order_no.') but sent no eSIM.');

            return;
        }

        $esim->forceFill([
            'esim_tran_no' => (string) ($profile['esimTranNo'] ?? '') ?: null,
            'iccid' => (string) ($profile['iccid'] ?? '') ?: null,
            'activation_code' => (string) $profile['ac'],
            'qr_code_url' => filled($profile['qrCodeUrl'] ?? null) ? mb_substr((string) $profile['qrCodeUrl'], 0, 250) : null,
            'expires_at' => filled($profile['expiredTime'] ?? null) ? rescue(fn () => \Illuminate\Support\Carbon::parse((string) $profile['expiredTime']), null, false) : null,
            'status' => EsimOrder::READY, 'issued_at' => now(), 'failure' => null,
        ])->save();

        $this->complete($esim);
    }

    /** The eSIM is with the customer: the order is finished (nothing is packed or sent), and they are told. */
    protected function complete(EsimOrder $esim): void
    {
        $order = $esim->order;
        if (! $order) {
            return;
        }
        $order->sellerOrders()->where('status', '!=', 'cancelled')->get()->each(
            fn ($part) => $part->forceFill(['status' => 'delivered', 'shipped_at' => $part->shipped_at ?? now(), 'delivered_at' => now()])->save()
        );
        if ($order->status !== 'cancelled') {
            $order->forceFill(['status' => 'delivered'])->save();
            app(OrderService::class)->awardRewards($order->fresh());
        }
        $this->tell($order, $esim->isTopUp() ? new \App\Notifications\EsimToppedUp($esim) : new EsimReady($esim));
        if (! $esim->isTopUp()) {
            $this->textLink($order, $esim);
        }
        app(EsimCare::class)->watchBalance();
    }

    protected function giveUpIfLate(EsimOrder $esim, string $reason): void
    {
        $since = $esim->order->paid_at ?? $esim->updated_at ?? now();
        if ($since->lt(now()->subMinutes(self::GIVE_UP_MINUTES))) {
            $this->fail($esim, $reason);
        } else {
            $esim->forceFill(['failure' => mb_substr($reason, 0, 250)])->save();
        }
    }

    /**
     * It cannot be issued: the order is cancelled (the refund is raised and the customer is told by
     * the cancellation), the customer gets a plain explanation, and the team an alert.
     */
    public function fail(EsimOrder $esim, string $reason): void
    {
        $esim->forceFill(['status' => EsimOrder::FAILED, 'failure' => mb_substr($reason, 0, 250)])->save();
        $order = $esim->order;
        if (! $order) {
            return;
        }
        try {
            app(OrderService::class)->updateOrderStatus($order->fresh(), 'cancelled');
        } catch (Throwable $e) {
            report($e);
        }
        \App\Support\TeamAlerts::send('payment_error', 'iruali: eSIM not issued for order '.$order->order_number.' ('.$esim->package_name.'). '.$reason.' The customer is being refunded.', route('admin.orders.show', $order));
        $this->tell($order, new EsimFailed($esim));
    }

    /**
     * To the buyer. An account without an email (signed up with a mobile number) gave one when
     * buying: the message goes there, since the eSIM has to reach them somewhere they can open it.
     */
    /**
     * The eSIM's private link by SMS as well: an email address typed wrongly would otherwise leave the buyer
     * with nothing, and the text is on their phone before they fly.
     */
    protected function textLink(Order $order, EsimOrder $esim): void
    {
        $phone = \App\Services\Sms\PhoneNumber::normalize($order->shipping_phone ?: $order->user?->phone);
        if (! $phone || ! $order->guest_token) {
            return;
        }
        try {
            $text = \App\Support\SmsTypes::render('esim_ready', ['place' => $esim->location_name ?: $esim->location_code, 'url' => $order->esimLink()]);
            if (trim((string) $text) !== '') {
                app(\App\Services\Sms\SmsManager::class)->send($phone, $text);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    public function tell(Order $order, \Illuminate\Notifications\Notification $notification): void
    {
        try {
            if ($order->user && blank($order->user->email) && filled($order->guest_email)) {
                \Illuminate\Support\Facades\Notification::route('mail', $order->guest_email)->notify($notification);

                return;
            }
            app(OrderNotifier::class)->sendToCustomer($order, $notification);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
