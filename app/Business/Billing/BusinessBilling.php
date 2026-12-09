<?php

namespace App\Business\Billing;

use App\Business\Notifications\BusinessChargeMade;
use App\Business\Notifications\BusinessFeaturePaused;
use App\Business\Notifications\BusinessFeatureWillPause;
use App\Business\Support\Num;
use App\Models\SellerAdjustment;
use App\Models\SellerPayout;
use App\Models\User;
use App\Services\GstService;
use App\Support\Audit;
use App\Support\OwnShop;
use Carbon\CarbonInterface as Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Charging for Business tools features (docs/BUSINESS_TOOLS_BUILD.md, part 1).
 *
 * - A feature with a price that is on makes its charges from the day it started to be charged for
 *   (ShopFeature::$billing_from: switched on with a price, a price put on it, on again after being off
 *   or read-only, its trial changed), or the day after its trial ends: a one-time feature once, a
 *   monthly feature one whole month at a time, in advance.
 * - Never for days it was free, off or read-only (set by an admin, or for an unpaid fee), nor while the
 *   shop was suspended or not a seller, and never twice for a month. A charge is never due before the
 *   day it is made, so a new charge always has its grace days.
 * - A charge is taken from the shop's next payout: it is a SellerAdjustment, and counts as paid when
 *   the payout that settles it is paid. An admin can record a transfer instead, or waive or void it.
 * - A charge still unpaid `business.grace_days` after its due day (or later: ShopFeature::$grace_until)
 *   turns its feature read-only: the shop still sees everything and changes nothing. Paying turns it on
 *   again at once, however it is paid.
 * - iruali's own shop is never charged, and `connections` stays free (ShopFeature::FREE).
 *
 * run() is the daily `business:bill`. It is safe to run any number of times a day.
 */
class BusinessBilling
{
    /** Months a feature can catch up on in one run (a feature left on for years makes no more than this at once) */
    protected const MAX_PERIODS_PER_RUN = 24;

    public function __construct(protected GstService $gst) {}

    /** @return array{charged: int, paid: int, paused: int, resumed: int, warned: int} */
    public function run(?Carbon $today = null): array
    {
        $today = ($today ?? now())->copy()->startOfDay();
        $counts = ['charged' => 0, 'paid' => 0, 'paused' => 0, 'resumed' => 0, 'warned' => 0];

        $counts['paid'] = $this->settleFromPayouts(null, $today);

        // A shop that is suspended or no longer a seller has no Business tools: its fees wait
        ShopFeature::where('state', ShopFeature::ON)->with('shop')->eachById(function (ShopFeature $feature) use ($today) {
            try {
                $this->waitForClosedShop($feature, $today);
            } catch (Throwable $e) {
                report($e);
            }
        });

        // Read-only for an overdue fee first, so a month that starts read-only is not charged below
        ShopFeatureCharge::where('status', ShopFeatureCharge::DUE)->with('shopFeature.shop')->eachById(function (ShopFeatureCharge $charge) use ($today, &$counts) {
            try {
                $feature = $charge->shopFeature;
                if ($feature === null || ! $this->open($feature->shop)) {
                    return; // a suspended shop is not turned read-only or told anything while it is suspended
                }
                if ($today->gt($charge->lastDay())) {
                    $counts['paused'] += $this->pause($feature, $charge) ? 1 : 0;
                } elseif ($feature->state === ShopFeature::ON && $today->gte($charge->warnFrom()) && ($charge->warned_at === null || $charge->warned_at->lt($charge->warnFrom()))) {
                    // Once for each day it would turn read-only on: again when an admin or a suspension gave it more time
                    $charge->forceFill(['warned_at' => now()])->save();
                    $this->tell($feature->shop, new BusinessFeatureWillPause($charge));
                    $counts['warned']++;
                }
            } catch (Throwable $e) {
                report($e);
            }
        });

        // On, with a price: read-only (for an unpaid fee or by an admin) and off are not charged
        ShopFeature::where('state', ShopFeature::ON)->whereNotNull('billing')->where('price', '>', 0)
            ->with('shop')->eachById(function (ShopFeature $feature) use ($today, &$counts) {
                try {
                    $counts['charged'] += $this->charge($feature, $today);
                } catch (Throwable $e) {
                    report($e); // one shop's problem never stops the others
                }
            });

        ShopFeature::whereNotNull('held_at')->eachById(function (ShopFeature $feature) use ($today, &$counts) {
            $counts['resumed'] += $this->resumeIfSettled($feature, $today) ? 1 : 0;
        });

        return $counts;
    }

    /** A shop that is charged and told: an approved seller, not suspended, not iruali's own shop */
    protected function open(?User $shop): bool
    {
        return $shop !== null && $shop->isSeller() && ! OwnShop::is($shop);
    }

    /**
     * A feature of a shop that is suspended or no longer a seller, each night while it is so: charging
     * starts again no earlier than tomorrow (so the closed days are never charged for), and its unpaid
     * fees have their grace days again from today (so a shop let back in is not read-only that morning).
     */
    protected function waitForClosedShop(ShopFeature $feature, Carbon $today): void
    {
        $shop = $feature->shop;
        if ($shop === null || $shop->isSeller() || OwnShop::is($shop)) {
            return;
        }
        $values = [];
        $tomorrow = $today->copy()->addDay();
        if ($feature->billing_from === null || $feature->billing_from->lt($tomorrow)) {
            $values['billing_from'] = $tomorrow->toDateString();
        }
        $grace = $today->copy()->addDays((int) config('business.grace_days', 14));
        if (($feature->grace_until === null || $feature->grace_until->lt($grace)) && $feature->charges()->where('status', ShopFeatureCharge::DUE)->exists()) {
            $values['grace_until'] = $grace->toDateString();
        }
        if ($values !== []) {
            $feature->forceFill($values)->save();
        }
    }

    /** The charges a feature owes up to today, made now; how many were made. */
    public function charge(ShopFeature $feature, Carbon $today): int
    {
        $shop = $feature->shop;
        // A shop that is suspended or no longer approved has no Business tools (BusinessAccess), so no fees
        if ($shop === null || ! $this->open($shop) || ! $feature->chargeable()) {
            return 0;
        }

        $made = DB::transaction(function () use ($feature, $today, $shop) {
            $row = ShopFeature::whereKey($feature->id)->lockForUpdate()->first();
            if ($row === null || ! $row->chargeable()) {
                return [];
            }
            $start = $this->firstDay($row);
            if ($start === null) {
                return [];
            }

            $made = [];
            if ($row->billing === ShopFeature::ONE_TIME) {
                // Once only: not again when a one-time charge is due, paid or waived. One made in error
                // and voided is made again (at the price now set; price zero for none), dated the day it is made
                if (! $row->charges()->whereNull('period_to')->where('status', '!=', ShopFeatureCharge::VOID)->exists() && $start->lte($today)) {
                    $made[] = $this->makeCharge($row, $shop, $today, null, $today);
                }

                return $made;
            }

            $from = $row->billed_until ? $row->billed_until->copy()->addDay() : $start;
            $from = $from->lt($start) ? $start : $from;
            for ($n = 0; $n < self::MAX_PERIODS_PER_RUN && $from->lte($today); $n++) {
                $to = $from->copy()->addMonthNoOverflow()->subDay();
                $made[] = $this->makeCharge($row, $shop, $from, $to, $today);
                $row->forceFill(['billed_until' => $to])->save();
                $from = $to->copy()->addDay();
            }

            return $made;
        });

        foreach ($made as $charge) {
            $this->tell($shop, new BusinessChargeMade($charge));
        }

        return count($made);
    }

    /** The first day a feature is charged for: the day it started to be charged for, or the day after its trial. */
    protected function firstDay(ShopFeature $feature): ?Carbon
    {
        $start = $feature->billing_from?->copy()->startOfDay();
        if ($start === null) {
            return null;
        }
        $afterTrial = $feature->trial_until?->copy()->addDay()->startOfDay();

        return $afterTrial !== null && $afterTrial->gt($start) ? $afterTrial : $start;
    }

    /**
     * Inside the caller's transaction, with the feature row locked. Due on the first day of its period,
     * but never before the day it is made: a charge is never overdue when it is made.
     */
    protected function makeCharge(ShopFeature $feature, User $shop, Carbon $from, ?Carbon $to, Carbon $today): ShopFeatureCharge
    {
        $amount = Num::toInt((string) $feature->price, Num::MONEY);
        // The price includes GST when iruali is registered: the GST part is worked out now, at today's rate
        $rate = Num::toInt($this->gst->rate(), 2); // hundredths of a percent
        $gst = $this->gst->platformRegistered() ? Num::divideRounded($amount * $rate, 10000 + $rate) : 0;
        $due = $from->lt($today) ? $today : $from;

        $charge = ShopFeatureCharge::create([
            'shop_id' => $shop->id,
            'shop_feature_id' => $feature->id,
            'feature' => $feature->feature,
            'period_from' => $from->toDateString(),
            'period_to' => $to?->toDateString(),
            'amount' => Num::toDecimal($amount, Num::MONEY),
            'gst_amount' => Num::toDecimal($gst, Num::MONEY),
            'status' => ShopFeatureCharge::DUE,
            'due_on' => $due->toDateString(),
        ]);
        $adjustment = SellerAdjustment::create([
            'seller_id' => $shop->id,
            'amount' => Num::toDecimal(-$amount, Num::MONEY),
            'reason' => mb_substr('Business tools: '.$feature->name().' ('.$charge->periodLabel().')', 0, 255),
            'shop_feature_charge_id' => $charge->id,
        ]);
        $charge->forceFill(['seller_adjustment_id' => $adjustment->id])->save();
        Audit::record('business.charge.made', $charge, ['shop_id' => $shop->id, 'feature' => $feature->feature, 'amount' => Num::toDecimal($amount, Num::MONEY), 'period' => $charge->periodLabel()]);

        return $charge;
    }

    /**
     * Charges whose payout has been paid count as paid, on the day it was paid, and a feature read-only
     * for them turns on again now; how many. All shops, or one ($shopId: a payout of the shop just paid,
     * ListingFollower::payoutPaid; or its own Business tools page).
     */
    public function settleFromPayouts(?int $shopId = null, ?Carbon $today = null): int
    {
        $settled = 0;
        $features = [];
        // By id, not by page: a charge settled here leaves the query, so paging by offset would skip others
        ShopFeatureCharge::where('status', ShopFeatureCharge::DUE)->whereNotNull('seller_adjustment_id')
            ->when($shopId !== null, fn ($q) => $q->where('shop_id', $shopId))
            ->whereHas('adjustment.payout', fn ($q) => $q->where('status', 'paid'))
            ->with('adjustment.payout')->eachById(function (ShopFeatureCharge $charge) use (&$settled, &$features) {
                $payout = $charge->adjustment?->payout;
                if (! $payout instanceof SellerPayout || ! $payout->isPaid()) {
                    return;
                }
                $done = DB::transaction(function () use ($charge, $payout) {
                    $locked = ShopFeatureCharge::whereKey($charge->id)->lockForUpdate()->first();
                    if ($locked === null || $locked->status !== ShopFeatureCharge::DUE) {
                        return false;
                    }
                    $locked->forceFill(['status' => ShopFeatureCharge::PAID, 'paid_by' => 'payout', 'paid_on' => ($payout->paid_at ?? now())->toDateString(), 'reference' => 'Payout #'.$payout->id])->save();

                    return true;
                });
                if ($done) {
                    $this->gst->numberBusinessReceipt($charge->fresh() ?? $charge);
                    $features[$charge->shop_feature_id] = true;
                    $settled++;
                }
            });

        ShopFeature::whereIn('id', array_keys($features))->whereNotNull('held_at')->get()
            ->each(fn (ShopFeature $feature) => $this->resumeIfSettled($feature, $today));

        return $settled;
    }

    /** Turn a feature read-only for an unpaid charge (once); whether it was turned. */
    protected function pause(ShopFeature $feature, ShopFeatureCharge $charge): bool
    {
        $paused = DB::transaction(function () use ($feature) {
            $row = ShopFeature::whereKey($feature->id)->lockForUpdate()->first();
            if ($row === null || $row->state !== ShopFeature::ON) {
                return false;
            }
            $row->forceFill(['state' => ShopFeature::READ_ONLY, 'held_at' => now(), 'grace_until' => null])->save();

            return true;
        });
        if ($paused) {
            $feature->forceFill(['state' => ShopFeature::READ_ONLY, 'held_at' => now(), 'grace_until' => null])->syncOriginal(); // its other charges see it read-only
            Audit::record('business.feature.paused', $feature, ['shop_id' => $feature->shop_id, 'feature' => $feature->feature, 'charge' => $charge->id]);
            $this->tell($feature->shop, new BusinessFeaturePaused($charge));
        }

        return $paused;
    }

    /**
     * A feature paused for non-payment turns on again when none of its charges is overdue; whether it did.
     * It is charged again from today: the days it was read-only are not charged for.
     */
    public function resumeIfSettled(ShopFeature $feature, ?Carbon $today = null): bool
    {
        $today = ($today ?? now())->copy()->startOfDay();
        $overdue = ShopFeatureCharge::where('shop_feature_id', $feature->id)->where('status', ShopFeatureCharge::DUE)->with('shopFeature')->get()
            ->contains(fn (ShopFeatureCharge $charge) => $today->gt($charge->lastDay()));
        if ($overdue) {
            return false;
        }

        $resumed = DB::transaction(function () use ($feature, $today) {
            $row = ShopFeature::whereKey($feature->id)->lockForUpdate()->first();
            if ($row === null || $row->held_at === null) {
                return false;
            }
            // Only a feature this class paused goes back on: one an admin set to read-only stays so
            $values = ['held_at' => null, 'grace_until' => null];
            if ($row->state === ShopFeature::READ_ONLY) {
                $values['state'] = ShopFeature::ON;
                $values['billing_from'] = ($row->billing_from !== null && $row->billing_from->gt($today) ? $row->billing_from : $today)->toDateString();
            }
            $row->forceFill($values)->save();

            return true;
        });
        if ($resumed) {
            Audit::record('business.feature.resumed', $feature, ['shop_id' => $feature->shop_id, 'feature' => $feature->feature]);
        }

        return $resumed;
    }

    /**
     * An admin records a bank transfer for a due charge. Its payout deduction is dropped, so the shop
     * does not pay twice. A charge already in a payout batch waiting to be paid cannot be: that payout
     * takes it.
     */
    public function recordTransfer(ShopFeatureCharge $charge, User $admin, ?string $reference): void
    {
        $this->close($charge, $admin, ShopFeatureCharge::PAID, $reference);
    }

    public function waive(ShopFeatureCharge $charge, User $admin): void
    {
        $this->close($charge, $admin, ShopFeatureCharge::WAIVED, null);
    }

    public function void(ShopFeatureCharge $charge, User $admin): void
    {
        $this->close($charge, $admin, ShopFeatureCharge::VOID, null);
    }

    protected function close(ShopFeatureCharge $charge, User $admin, string $status, ?string $reference): void
    {
        DB::transaction(function () use ($charge, $admin, $status, $reference) {
            $locked = ShopFeatureCharge::whereKey($charge->id)->lockForUpdate()->first();
            if ($locked === null || $locked->status !== ShopFeatureCharge::DUE) {
                throw new RuntimeException('This charge is no longer due.');
            }
            $adjustment = $locked->seller_adjustment_id ? SellerAdjustment::whereKey($locked->seller_adjustment_id)->lockForUpdate()->first() : null;
            if ($adjustment !== null && $adjustment->payout_id !== null) {
                $payout = SellerPayout::find($adjustment->payout_id);
                throw new RuntimeException($payout?->isPaid()
                    ? 'This charge was already taken from payout #'.$adjustment->payout_id.'.'
                    : 'This charge is in payout #'.$adjustment->payout_id.', which is waiting to be paid: it is taken there. Cancel that payout batch first to change it.');
            }
            $adjustment?->delete();
            $locked->forceFill([
                'status' => $status,
                'seller_adjustment_id' => null,
                'paid_by' => $status === ShopFeatureCharge::PAID ? 'transfer' : null,
                'paid_on' => $status === ShopFeatureCharge::PAID ? now()->toDateString() : null,
                'reference' => $reference !== null ? mb_substr(trim($reference), 0, 100) : null,
                'recorded_by' => $admin->id,
            ])->save();
        });

        $charge->refresh();
        Audit::record('business.charge.'.$status, $charge, ['shop_id' => $charge->shop_id, 'feature' => $charge->feature, 'amount' => (string) $charge->amount, 'reference' => $reference]);
        if ($status === ShopFeatureCharge::PAID) {
            $this->gst->numberBusinessReceipt($charge);
        }
        if ($charge->shopFeature !== null) {
            $this->resumeIfSettled($charge->shopFeature);
        }
    }

    protected function tell(?User $shop, \Illuminate\Notifications\Notification $notification): void
    {
        if ($shop === null) {
            return;
        }
        try {
            $shop->notify($notification);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
