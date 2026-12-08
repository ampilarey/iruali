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
 * The write rules sit in the insert and in the "which row" part of every save and delete, not in
 * model events: saveQuietly(), deleteQuietly() and withoutEvents() skip events, and must not skip
 * these. Query-builder inserts (insert(), upsert()) skip models altogether, so Business tools code
 * does not use them (ShopIsolationTest checks).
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
    }

    /**
     * A new record takes the shop that is set; none set, or another shop given, throws.
     */
    protected function performInsert(Builder $query)
    {
        $shop = BusinessContext::requireShopId();
        $given = $this->getAttribute('shop_id');
        if ($given !== null && (int) $given !== $shop) {
            throw new ShopMismatch('Business tools: a record cannot be made for another shop.');
        }
        $this->setAttribute('shop_id', $shop);

        return parent::performInsert($query);
    }

    /**
     * Every update and delete of one record names its row through here: a record of another shop,
     * or one being moved to another shop, throws, and the statement itself is kept to the shop.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    protected function setKeysForSaveQuery($query)
    {
        $shop = BusinessContext::requireShopId();
        if ((int) $this->getOriginal('shop_id') !== $shop) {
            throw new ShopMismatch('Business tools: this record belongs to another shop.');
        }
        if ($this->isDirty('shop_id')) {
            throw new ShopMismatch('Business tools: a record cannot move to another shop.');
        }

        parent::setKeysForSaveQuery($query); // adds "where id = …" to this same query
        $query->where($this->qualifyColumn('shop_id'), $shop);

        return $query;
    }
}
