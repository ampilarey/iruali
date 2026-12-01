<?php

namespace App\Services\Esim;

use App\Models\EsimPackage;
use App\Models\Setting;

/**
 * What a customer pays for a plan, in MVR: the wholesale price in US dollars, at the exchange rate
 * and with the margin the owner set (Admin → eSIM), rounded up. One margin for everything, or a
 * different one for a destination ("IN 30", one per line). GST, when iruali is registered, is
 * inside this price like every price on the site.
 */
class EsimPricing
{
    public static function usdRate(): float
    {
        $rate = (float) Setting::get('esim_usd_rate');

        return $rate > 0 ? $rate : (float) config('esim.defaults.usd_rate');
    }

    public static function marginPercent(?string $locationCode = null): float
    {
        if ($locationCode !== null && array_key_exists(strtoupper($locationCode), $margins = self::marginsByLocation())) {
            return $margins[strtoupper($locationCode)];
        }
        $saved = Setting::get('esim_margin_percent');

        return $saved === null || $saved === '' ? (float) config('esim.defaults.margin_percent') : max(0, (float) $saved);
    }

    /** Prices are rounded up to a multiple of this many MVR (1, 5, 10...). */
    public static function roundTo(): float
    {
        $round = (float) Setting::get('esim_round_to');

        return $round > 0 ? $round : (float) config('esim.defaults.round_to');
    }

    /**
     * @return array<string, float> destination code => margin %
     */
    public static function marginsByLocation(): array
    {
        $out = [];
        foreach (preg_split('/\R/', (string) Setting::get('esim_margins')) ?: [] as $line) {
            if (preg_match('/^\s*([A-Za-z0-9!-]{2,30})\s*[=:\s]\s*([0-9]+(?:\.[0-9]+)?)\s*%?\s*$/', $line, $m)) {
                $out[strtoupper($m[1])] = (float) $m[2];
            }
        }

        return $out;
    }

    /** A wholesale price (1/10,000 USD) in MVR at today's rate. */
    public function costOf(int $units): float
    {
        return round($units / 10000 * self::usdRate(), 2);
    }

    /** What a customer pays for something that costs $units (1/10,000 USD): a top-up plan, say. */
    public function priceOf(int $units, ?string $locationCode = null): float
    {
        $raw = $this->costOf($units) * (1 + self::marginPercent($locationCode) / 100);
        $step = self::roundTo();

        return round(ceil(round($raw / $step, 6)) * $step, 2);
    }

    /** The wholesale cost in MVR at today's rate, for $days of a daily plan. */
    public function cost(EsimPackage $package, int $days = 1): float
    {
        return round($package->costUsd() * max(1, $package->isDaily() ? $days : 1) * self::usdRate(), 2);
    }

    /** A sale on every plan: this % off the usual price (Admin → Travel eSIMs). 0 when there is none. */
    public static function salePercent(): float
    {
        return min(90, max(0, (float) Setting::get('esim_sale_percent')));
    }

    /** The usual selling price in MVR: cost, margin, rounded up. */
    public function listPrice(EsimPackage $package, int $days = 1): float
    {
        $raw = $this->cost($package, $days) * (1 + self::marginPercent($package->location_code) / 100);
        $step = self::roundTo();

        return round(ceil(round($raw / $step, 6)) * $step, 2);
    }

    /** What the customer pays in MVR: the usual price, less the sale when one runs. Never under the cost. */
    public function price(EsimPackage $package, int $days = 1): float
    {
        $list = $this->listPrice($package, $days);
        $sale = self::salePercent();
        if ($sale <= 0) {
            return $list;
        }
        $step = self::roundTo();
        $floor = round(ceil(round($this->cost($package, $days) / $step, 6)) * $step, 2);

        // Rounded down, so the customer gets at least the sale that is advertised; the cost is still the floor
        return min($list, max($floor, round(floor(round($list * (1 - $sale / 100) / $step, 6)) * $step, 2)));
    }

    /**
     * The "% off" to show on a plan: the sale's own figure when the plan gets at least that, else what it really
     * gets (the cost floor held the price up). 0 when the plan is not reduced.
     */
    public function offPercent(EsimPackage $package, int $days = 1): int
    {
        $list = $this->listPrice($package, $days);
        $price = $this->price($package, $days);
        if ($list <= 0 || $price >= $list) {
            return 0;
        }
        $real = ($list - $price) / $list * 100;

        return (int) floor(round(min($real, self::salePercent()), 4));
    }

    /** The sale is as large as the margin (or larger): plans are sold at about what they cost. */
    public static function saleEatsMargin(?string $locationCode = null): bool
    {
        $margin = self::marginPercent($locationCode);

        return self::salePercent() > 0 && self::salePercent() >= $margin / (100 + $margin) * 100 - 0.01;
    }

    public function profit(EsimPackage $package, int $days = 1): float
    {
        return round($this->price($package, $days) - $this->cost($package, $days), 2);
    }
}
