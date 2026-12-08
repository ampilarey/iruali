<?php

namespace App\Business\Support;

use App\Models\User;
use Closure;

/**
 * The shop whose Business tools records this request, job or Telegram message works on
 * (docs/BUSINESS_TOOLS_BUILD.md → "One scope for every model"). Every model in app/Business/Models
 * reads it through the OfShop trait: with no shop set, a query finds nothing and a save throws.
 *
 * Set by the business middleware from CurrentShop on a Seller Centre request, and by hand with for()
 * around jobs, console commands and Telegram handlers. One instance per request or job (bound as
 * scoped in AppServiceProvider), so a shop set for one request never leaks into the next. There is
 * deliberately no "every shop" switch: admin reports use their own queries that name the shop.
 */
final class BusinessContext
{
    private ?int $shopId = null;

    public static function shopId(): ?int
    {
        return app(self::class)->shopId;
    }

    /** The shop now set; throws when there is none (a save outside any shop is a bug, never a guess). */
    public static function requireShopId(): int
    {
        return self::shopId() ?? throw new MissingShop('Business tools: no shop is set for this request (BusinessContext).');
    }

    public static function set(User|int $shop): void
    {
        $id = $shop instanceof User ? (int) $shop->getKey() : $shop;
        if ($id <= 0) {
            throw new MissingShop('Business tools: a shop id must be a positive number.');
        }
        app(self::class)->shopId = $id;
    }

    public static function clear(): void
    {
        app(self::class)->shopId = null;
    }

    /**
     * Run $work for this shop, then put back whatever was set before (also when $work throws).
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public static function for(User|int $shop, Closure $work): mixed
    {
        $before = self::shopId();
        self::set($shop);
        try {
            return $work();
        } finally {
            $before === null ? self::clear() : self::set($before);
        }
    }
}
