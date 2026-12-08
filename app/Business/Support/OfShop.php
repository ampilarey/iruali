<?php

namespace App\Business\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Every Business tools model belongs to one shop (its `shop_id` column, the shop owner's user id) and
 * only that shop's records are ever seen or changed (docs/BUSINESS_TOOLS_BUILD.md → "One scope for
 * every model"):
 *
 * - every query is limited to BusinessContext's shop, and finds nothing when no shop is set;
 * - a new record takes that shop, and cannot be made with no shop set or for another shop;
 * - a record cannot be saved or deleted while another shop is set, nor moved to another shop.
 *
 * tests/Feature/Business/ShopIsolationTest fails for any model in app/Business/Models without it.
 *
 * @mixin Model
 */
trait OfShop
{
    public static function bootOfShop(): void
    {
        static::addGlobalScope('shop', function (Builder $query): void {
            $shop = BusinessContext::shopId();
            $shop === null
                ? $query->whereRaw('1 = 0')
                : $query->where($query->getModel()->qualifyColumn('shop_id'), $shop);
        });

        static::creating(function (Model $record): void {
            $shop = BusinessContext::requireShopId();
            $given = $record->getAttribute('shop_id');
            if ($given !== null && (int) $given !== $shop) {
                throw new ShopMismatch('Business tools: a record cannot be made for another shop.');
            }
            $record->setAttribute('shop_id', $shop);
        });

        static::updating(function (Model $record): void {
            if ($record->isDirty('shop_id')) {
                throw new ShopMismatch('Business tools: a record cannot move to another shop.');
            }
            self::mustBeCurrentShop($record);
        });

        static::deleting(fn (Model $record) => self::mustBeCurrentShop($record));
    }

    /** A record loaded for one shop is never written while another shop is set (saves skip the query scope). */
    protected static function mustBeCurrentShop(Model $record): void
    {
        if ((int) $record->getOriginal('shop_id') !== BusinessContext::requireShopId()) {
            throw new ShopMismatch('Business tools: this record belongs to another shop.');
        }
    }
}
