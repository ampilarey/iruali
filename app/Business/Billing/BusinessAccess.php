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
    public static function state(?User $shop, string $feature): string
    {
        if ($shop === null || ! array_key_exists($feature, (array) config('business.features')) || ! $shop->isSeller()) {
            return ShopFeature::OFF;
        }
        if (OwnShop::is($shop)) {
            return ShopFeature::ON;
        }

        $states = ShopFeature::where('shop_id', $shop->id)->pluck('state', 'feature');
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
