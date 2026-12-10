<?php

namespace App\Business\Billing;

use App\Models\User;
use App\Support\OwnShop;

/**
 * What a shop may do with each Business tools feature (docs/BUSINESS_TOOLS_BUILD.md, part 1):
 * "on" (use it), "read_only" (see and export, change nothing) or "off" (not there at all).
 *
 * iruali's own shop has every feature on, free. "people" has no switch of its own: it is on when a paid
 * feature is on, read-only when the others are only read-only or free (trade connections).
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

    /**
     * A former or suspended shop that still has Business tools records it may see read-only and download
     * (My Account → Business records, and iruali's support view): a suspended shop for as long as it is
     * suspended, a closed one for KEEP_DAYS after its tools were switched off (keptUntil()).
     */
    public static function keepsRecords(?User $user): bool
    {
        if ($user === null || $user->isSeller() || \App\Business\Support\BusinessContext::for($user, fn () => \App\Business\Models\Setting::current()) === null) {
            return false;
        }

        return $user->status === 'suspended' || self::keptUntil($user) !== null;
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

        return self::statesOf(ShopFeature::where('shop_id', $shop->id)->get(['feature', 'state', 'turned_off_at']))[$feature] ?? ShopFeature::OFF;
    }

    /**
     * Every feature's state from one shop's rows (an approved seller, not iruali's own shop): a feature
     * switched off stays read-only for KEEP_DAYS, so the shop can still see and download it; "people"
     * is on with a paid feature on, read-only with any other feature readable.
     *
     * @param  iterable<ShopFeature>  $rows
     * @return array<string, string>
     */
    public static function statesOf(iterable $rows): array
    {
        $rowStates = [];
        foreach ($rows as $row) {
            $rowStates[$row->feature] = $row->state === ShopFeature::OFF && $row->turned_off_at !== null && $row->turned_off_at->gt(now()->subDays(self::KEEP_DAYS))
                ? ShopFeature::READ_ONLY : $row->state;
        }

        $states = [];
        foreach (array_keys((array) config('business.features')) as $key) {
            $states[$key] = in_array($rowStates[$key] ?? null, ShopFeature::STATES, true) ? (string) $rowStates[$key] : ShopFeature::OFF;
        }
        // People and the books are open to write only with a paid tool on: a free one (trade connections)
        // or tools read-only (for an unpaid fee, by an admin, switched off) leave them readable only
        $others = array_diff_key($states, ['people' => true]);
        $paid = array_diff_key($others, array_flip(ShopFeature::FREE));
        $states['people'] = match (true) {
            in_array(ShopFeature::ON, $paid, true) => ShopFeature::ON,
            in_array(ShopFeature::ON, $others, true), in_array(ShopFeature::READ_ONLY, $others, true) => ShopFeature::READ_ONLY,
            default => ShopFeature::OFF,
        };

        return $states;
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
