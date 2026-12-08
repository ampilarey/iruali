<?php

namespace App\Business\Billing;

use App\Models\User;
use App\Support\OwnShop;

/**
 * What a shop may do with each Business tools feature (docs/BUSINESS_TOOLS_BUILD.md, part 1):
 * "on" (use it), "read_only" (see and export, change nothing) or "off" (not there at all).
 *
 * iruali's own shop has every feature on, free. "people" has no switch of its own: it is on when any
 * other feature is on, read-only when the best of them is read-only.
 */
class BusinessAccess
{
    /** Days a switched-off feature, or a closed shop's records, stay readable and downloadable */
    public const KEEP_DAYS = 90;

    /**
     * A shop that closed (rejected or suspended): every feature is switched off now, so its records stay
     * downloadable from My Account for KEEP_DAYS.
     */
    public static function shopClosed(User $shop): void
    {
        ShopFeature::where('shop_id', $shop->id)->where('state', '!=', ShopFeature::OFF)->get()
            ->each(fn (ShopFeature $row) => $row->forceFill(['state' => ShopFeature::OFF])->save());
    }

    /** Until when a closed shop (no longer a seller) can still download its records; null when it cannot. */
    public static function keptUntil(User $shop): ?\Illuminate\Support\Carbon
    {
        $last = ShopFeature::where('shop_id', $shop->id)->whereNotNull('turned_off_at')->max('turned_off_at');
        if ($last === null) {
            return null;
        }
        $until = \Illuminate\Support\Carbon::parse($last)->addDays(self::KEEP_DAYS);

        return $until->isFuture() ? $until : null;
    }

    public static function state(?User $shop, string $feature): string
    {
        if ($shop === null || ! array_key_exists($feature, (array) config('business.features')) || ! $shop->isSeller()) {
            return ShopFeature::OFF;
        }
        if (OwnShop::is($shop)) {
            return ShopFeature::ON;
        }

        // A feature switched off stays read-only for KEEP_DAYS, so the shop can still see and download it
        $states = ShopFeature::where('shop_id', $shop->id)->get(['feature', 'state', 'turned_off_at'])->mapWithKeys(fn (ShopFeature $row) => [
            $row->feature => $row->state === ShopFeature::OFF && $row->turned_off_at !== null && $row->turned_off_at->gt(now()->subDays(self::KEEP_DAYS))
                ? ShopFeature::READ_ONLY : $row->state,
        ]);
        if ($feature !== 'people') {
            return in_array($states[$feature] ?? null, ShopFeature::STATES, true) ? (string) $states[$feature] : ShopFeature::OFF;
        }

        $others = $states->except('people');

        return match (true) {
            $others->contains(ShopFeature::ON) => ShopFeature::ON,
            $others->contains(ShopFeature::READ_ONLY) => ShopFeature::READ_ONLY,
            default => ShopFeature::OFF,
        };
    }

    public static function on(?User $shop, string $feature): bool
    {
        return self::state($shop, $feature) === ShopFeature::ON;
    }

    public static function readable(?User $shop, string $feature): bool
    {
        return self::state($shop, $feature) !== ShopFeature::OFF;
    }
}
