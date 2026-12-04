<?php

namespace App\Services\Ai;

use App\Models\User;
use App\Support\OwnShop;

/**
 * Which shops may use the listing helper (docs/AI_LISTING_BUILD.md). Part 2: the helper is on and the
 * shop is iruali's own (App\Support\OwnShop). Part 5 opens it to shops an admin allows.
 */
class AiAccess
{
    public static function allowed(?User $shop): bool
    {
        if ($shop === null || ! app(AiSettings::class)->on()) {
            return false;
        }

        return OwnShop::is($shop);
    }
}
