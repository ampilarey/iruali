<?php

namespace App\Support;

/**
 * Selling options that share one stock. A product with variants can keep ONE stock figure, counted in a
 * unit (pieces, grams or millilitres), and each variant is a selling option that uses a set number of
 * that unit: "1 piece" uses 1 and "Box of 24" uses 24; "250 g" uses 250.
 *
 * How it fits the rest of the shop, which counts every cart and order quantity in whole units of a variant:
 *  - products.stock_quantity is the shared stock, in the unit;
 *  - each variant's stock_quantity is worked out from it (the shared stock divided by the variant's units,
 *    rounded down), by Product::syncStockFromVariants(), so every stock check elsewhere reads it as usual;
 *  - an order takes quantity × units from the shared stock, and a cancellation or a return puts the same
 *    back (OrderService::takeStock(), restock()).
 * Such a product takes no pre-orders: a pre-order promises units of stock that has not arrived.
 */
class StockUnits
{
    public const UNITS = ['piece', 'g', 'ml'];

    public const MAX_UNITS = 1000000;

    /** @return array<string, string> the unit and its name for a form */
    public static function options(): array
    {
        return ['piece' => __('Pieces'), 'g' => __('Grams (g)'), 'ml' => __('Millilitres (ml)')];
    }

    /** An amount of the unit in words: "24 pieces", "250 g", "1.5 kg", "2 l". */
    public static function amount(int $units, ?string $unit): string
    {
        if ($unit === 'g' || $unit === 'ml') {
            [$small, $large] = $unit === 'g' ? ['g', 'kg'] : ['ml', 'l'];

            return $units >= 1000 ? rtrim(rtrim(number_format($units / 1000, 3, '.', ','), '0'), '.').' '.$large : number_format($units).' '.$small;
        }

        return trans_choice(':count piece|:count pieces', $units, ['count' => number_format($units)]);
    }

    /**
     * What an option's price works out to, for comparing options: per piece, or per 100 g / 100 ml.
     * Null for an option of one piece (its price is that already).
     *
     * @return array{price: float, per: string}|null
     */
    public static function unitPrice(float $price, int $units, ?string $unit): ?array
    {
        if ($units < 1 || ! in_array($unit, self::UNITS, true)) {
            return null;
        }
        if ($unit === 'piece') {
            return $units > 1 ? ['price' => round($price / $units, 2), 'per' => __('each')] : null;
        }

        return ['price' => round($price / $units * 100, 2), 'per' => $unit === 'g' ? __('per 100 g') : __('per 100 ml')];
    }

    /**
     * What a price for some grams or millilitres comes to per kilogram or litre, as shops and shoppers
     * think of it. Null for pieces.
     *
     * @return array{price: float, per: string}|null
     */
    public static function largePrice(float $price, int $units, ?string $unit): ?array
    {
        if ($units < 1 || ! in_array($unit, ['g', 'ml'], true)) {
            return null;
        }

        return ['price' => round($price / $units * 1000, 2), 'per' => $unit === 'g' ? __('per kg') : __('per litre')];
    }
}
