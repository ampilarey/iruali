<?php

namespace App\Support;

use App\Models\Setting;
use App\Models\User;

/**
 * iruali's own shop (Admin → Settings → Payments → "iruali's own shop"): the one shop that is iruali
 * itself, not an outside vendor. It is run like any shop (Seller Centre, product approval, orders,
 * returns), but its sales are iruali's own income: no commission is taken, nothing is paid out to
 * it, and its invoices carry the company's details and GST number from Admin → Settings. Travel
 * eSIMs and gift cards are sold by it (docs/ESIM_PLAN.md).
 */
class OwnShop
{
    /** @var array{0: int, 1: ?User}|null [the setting it was read for, the shop] */
    protected static ?array $memo = null;

    public static function id(): ?int
    {
        return self::get()?->id;
    }

    /** The shop, if one is chosen and it is still an approved shop. */
    public static function get(): ?User
    {
        $id = (int) Setting::get('own_shop_id');
        if ($id <= 0) {
            return self::$memo = null;
        }
        if (self::$memo === null || self::$memo[0] !== $id) {
            $shop = User::find($id);
            self::$memo = [$id, $shop && $shop->is_seller && $shop->seller_approved ? $shop : null];
        }

        return self::$memo[1];
    }

    public static function is(User|int|string|null $shop): bool
    {
        $id = $shop instanceof User ? $shop->id : $shop;

        return $id !== null && (int) $id > 0 && (int) $id === (int) Setting::get('own_shop_id') && self::get() !== null;
    }

    /** Tests and long-running commands: forget what was read. */
    public static function flush(): void
    {
        self::$memo = null;
    }
}
