<?php

namespace App\Support;

/**
 * Quantity prices: "from 12, MVR 42 each; from 48, MVR 38 each". Up to three steps, set by the shop on a
 * product without variants or on one of its variants. A cart line pays the step its own quantity reaches
 * (lines are not added together), and never more than the price it would pay without steps, so a sale
 * price under a step still wins. Everything after the unit price (multi-buy, shop codes, vouchers) works
 * on that price as on any other (CartItem::getUnitPriceAttribute()).
 */
class QuantityPrices
{
    public const MAX_STEPS = 3;

    /**
     * The steps as stored: whole quantities from 2 up, each once, lowest first, with a price above zero.
     *
     * @param  mixed  $rows  rows of min_qty and price, as a form sends them
     * @return list<array{min_qty: int, price: float}>
     */
    public static function clean(mixed $rows): array
    {
        $steps = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $from = (int) (is_array($row) ? ($row['min_qty'] ?? 0) : 0);
            $price = round((float) (is_array($row) ? ($row['price'] ?? 0) : 0), 2);
            if ($from >= 2 && $price > 0) {
                $steps[$from] = ['min_qty' => $from, 'price' => $price];
            }
        }
        ksort($steps);

        return array_slice(array_values($steps), 0, self::MAX_STEPS);
    }

    /**
     * What one unit costs at this quantity.
     *
     * @param  mixed  $steps  as clean() stores them
     */
    public static function priceFor(mixed $steps, int $quantity, float $price): float
    {
        foreach (self::clean($steps) as $step) {
            if ($quantity >= $step['min_qty']) {
                $price = min($price, $step['price']);
            }
        }

        return round($price, 2);
    }

    /**
     * The steps in words, for the product page: "12+ MVR 42.00 each".
     *
     * @return list<string>
     */
    public static function lines(mixed $steps): array
    {
        return array_map(fn (array $step) => __(':count+ :price each', ['count' => $step['min_qty'], 'price' => Money::format($step['price'])]), self::clean($steps));
    }
}
