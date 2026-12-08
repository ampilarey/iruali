<?php

namespace App\Business\Support;

use InvalidArgumentException;

/**
 * Exact arithmetic for Business tools (docs/BUSINESS_TOOLS_BUILD.md → "Numbers"). Money is summed in
 * whole laari (2 decimals), quantities in thousandths (3 decimals), unit costs in ten-thousandths
 * (4 decimals): always as integers, never by adding floats. Database columns hold the decimal text
 * (decimal(14,2), decimal(14,3), decimal(14,4)); toInt() and toDecimal() convert between the two.
 */
final class Num
{
    public const MONEY = 2;

    public const QUANTITY = 3;

    public const COST = 4;

    /**
     * A decimal value as a whole number of its smallest unit: toInt('12.345', 3) is 12345,
     * toInt('-0.5', 2) is -50. More decimals than $scale are rounded half away from zero. A float is
     * accepted (and read through its shortest exact text), but text from the database or a form is
     * what this is for.
     */
    public static function toInt(string|int|float|null $value, int $scale): int
    {
        if ($value === null || $value === '') {
            return 0;
        }
        if (is_int($value)) {
            return $value * 10 ** $scale;
        }
        $text = is_float($value) ? self::floatText($value) : str_replace([',', ' '], '', trim($value));
        if (! preg_match('/^([+-]?)(\d*)(?:\.(\d*))?$/', $text, $m) || ($m[2] === '' && ($m[3] ?? '') === '')) {
            throw new InvalidArgumentException("Not a number: '{$value}'");
        }
        $whole = $m[2] === '' ? '0' : $m[2];
        $fraction = $m[3] ?? '';
        $kept = str_pad(substr($fraction, 0, $scale), $scale, '0');
        $int = (int) ($whole.$kept);
        // Round half away from zero on the first dropped digit
        if (strlen($fraction) > $scale && (int) $fraction[$scale] >= 5) {
            $int++;
        }

        return $m[1] === '-' ? -$int : $int;
    }

    /** A whole number of the smallest unit back as decimal text: toDecimal(12345, 3) is '12.345'. */
    public static function toDecimal(int $value, int $scale): string
    {
        $sign = $value < 0 ? '-' : '';
        $digits = str_pad((string) abs($value), $scale + 1, '0', STR_PAD_LEFT);

        return $scale === 0 ? $sign.$digits : $sign.substr($digits, 0, -$scale).'.'.substr($digits, -$scale);
    }

    /** A quantity for people to read, without trailing zeros: plain(2500, 3) is "2.5", plain(4000, 3) is "4". */
    public static function plain(int $value, int $scale): string
    {
        $decimal = self::toDecimal($value, $scale);

        return str_contains($decimal, '.') ? rtrim(rtrim($decimal, '0'), '.') : $decimal;
    }

    /**
     * Price × quantity in laari: a unit price in laari times a quantity in thousandths, rounded half
     * away from zero to the laari. lineTotal(1250, 2500) is 3125 (MVR 12.50 × 2.5 = MVR 31.25).
     */
    public static function lineTotal(int $priceLaari, int $quantityMilli): int
    {
        return self::divideRounded($priceLaari * $quantityMilli, 1000);
    }

    /** $numerator / $denominator rounded half away from zero, in integers. */
    public static function divideRounded(int $numerator, int $denominator): int
    {
        if ($denominator === 0) {
            throw new InvalidArgumentException('Division by zero');
        }
        if ($denominator < 0) {
            [$numerator, $denominator] = [-$numerator, -$denominator];
        }
        $quotient = intdiv(abs($numerator), $denominator);
        if ((abs($numerator) % $denominator) * 2 >= $denominator) {
            $quotient++;
        }

        return $numerator < 0 ? -$quotient : $quotient;
    }

    /**
     * Divide $total (whole units: laari, thousandths) by $weights so the parts add up to $total
     * exactly. Each part is rounded down first; the units left over go one each to the parts with
     * the largest remainders (ties: the earlier key). Keys are kept. Weights must be zero or more,
     * and not all zero.
     *
     * split(1000, ['boat' => 2, 'captain' => 2, 'crew' => 1]) is ['boat' => 400, 'captain' => 400, 'crew' => 200].
     *
     * @template K of array-key
     *
     * @param  array<K, int>  $weights
     * @return array<K, int>
     */
    public static function split(int $total, array $weights): array
    {
        $sum = array_sum($weights);
        if ($weights === [] || $sum <= 0 || min($weights) < 0) {
            throw new InvalidArgumentException('Weights must be zero or more, and not all zero');
        }
        $sign = $total < 0 ? -1 : 1;
        $abs = abs($total);
        $parts = $remainders = [];
        foreach ($weights as $key => $weight) {
            $parts[$key] = intdiv($abs * $weight, $sum);
            $remainders[$key] = ($abs * $weight) % $sum;
        }
        $left = $abs - array_sum($parts);
        // Largest remainder first; a stable sort keeps the earlier key first on a tie
        $order = array_keys($remainders);
        usort($order, fn ($a, $b) => $remainders[$b] <=> $remainders[$a]);
        foreach (array_slice($order, 0, $left) as $key) {
            $parts[$key]++;
        }

        return array_map(fn (int $part) => $sign * $part, $parts);
    }

    /** A float's shortest text that reads back as the same float, without exponent. */
    private static function floatText(float $value): string
    {
        if (! is_finite($value)) {
            throw new InvalidArgumentException('Not a finite number');
        }
        $text = rtrim(rtrim(sprintf('%.15F', $value), '0'), '.');
        foreach (range(1, 17) as $digits) {
            $short = sprintf('%.'.$digits.'G', $value);
            if ((float) $short === $value) {
                $text = str_contains($short, 'E') ? $text : $short;
                break;
            }
        }

        return $text === '' || $text === '-' ? '0' : $text;
    }
}
