<?php

namespace App\Services\Ai;

use App\Models\User;
use App\Support\OwnShop;

/**
 * Which shops may use the listing helper (docs/AI_LISTING_BUILD.md): the helper is on, and the shop is
 * iruali's own (App\Support\OwnShop, always free), or "Other shops may use it" is on and an admin allowed this
 * shop, which is an approved seller that is not suspended.
 */
class AiAccess
{
    public static function allowed(?User $shop): bool
    {
        if ($shop === null || ! app(AiSettings::class)->on()) {
            return false;
        }

        if (OwnShop::is($shop)) {
            return true;
        }

        return app(AiSettings::class)->vendorsEnabled() && $shop->ai_listings_allowed && $shop->isSeller();
    }

    /** A shop that could ask for the helper: it is on for other shops, and this one is not allowed yet. */
    public static function canAsk(?User $shop): bool
    {
        return $shop !== null && app(AiSettings::class)->on() && app(AiSettings::class)->vendorsEnabled()
            && ! self::allowed($shop) && $shop->isSeller();
    }
}
