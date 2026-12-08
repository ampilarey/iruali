<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Finding a Business tools trade invitation by its code (part 12). The one look-up across shops: the
 * code says which shop invited, and everything after it is done inside that shop's books
 * (BusinessContext), so it lives outside app/Business, whose models only ever see one shop.
 */
class BusinessInvites
{
    /** @return array{shop_id: int, link_id: int}|null */
    public static function find(string $code): ?array
    {
        if (! preg_match('/^[A-Za-z0-9]{32}$/', $code)) {
            return null;
        }
        $row = DB::table('biz_links')->where('code_hash', hash('sha256', $code))->where('status', 'invited')->first(['id', 'shop_id']);

        return $row ? ['shop_id' => (int) $row->shop_id, 'link_id' => (int) $row->id] : null;
    }

    /** The other side's link of a linked pair: [shop, link] of the shop this shop's link points at. */
    public static function counterpart(int $shopId, int $otherShopId): ?int
    {
        $id = DB::table('biz_links')->where('shop_id', $otherShopId)->where('other_shop_id', $shopId)->where('status', 'linked')->value('id');

        return $id !== null ? (int) $id : null;
    }

    /** How many shops a shop trades with on iruali, and since when (its public page shows only this). */
    public static function badge(int $shopId): ?array
    {
        $row = DB::table('biz_links')->where('shop_id', $shopId)->where('status', 'linked')->selectRaw('COUNT(*) AS c, MIN(linked_at) AS since')->first();

        return $row && (int) $row->c > 0 ? ['count' => (int) $row->c, 'since' => (string) $row->since] : null;
    }
}
