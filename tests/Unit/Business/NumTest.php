<?php

namespace Tests\Unit\Business;

use App\Business\Support\Num;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/** Exact arithmetic for Business tools: integers of the smallest unit, never added-up floats. */
class NumTest extends TestCase
{
    public function test_decimal_text_to_whole_units_and_back(): void
    {
        $this->assertSame(1234, Num::toInt('12.34', Num::MONEY));
        $this->assertSame(12345, Num::toInt('12.345', Num::QUANTITY));
        $this->assertSame(-50, Num::toInt('-0.5', Num::MONEY));
        $this->assertSame(5, Num::toInt('.05', Num::MONEY));
        $this->assertSame(1200, Num::toInt('12', Num::MONEY));
        $this->assertSame(123456789, Num::toInt('1,234,567.89', Num::MONEY));
        $this->assertSame(1235, Num::toInt('12.345', Num::MONEY), 'half rounds away from zero');
        $this->assertSame(-1235, Num::toInt('-12.345', Num::MONEY));
        $this->assertSame(1234, Num::toInt('12.344', Num::MONEY));
        $this->assertSame(0, Num::toInt(null, Num::MONEY));
        $this->assertSame(0, Num::toInt('', Num::MONEY));
        $this->assertSame(700, Num::toInt(7, Num::MONEY));
        // Floats are read through their shortest text: 0.1 + 0.2 is not 0.30000000000000004 laari
        $this->assertSame(30, Num::toInt(0.1 + 0.2, Num::MONEY));
        $this->assertSame(1999, Num::toInt(19.99, Num::MONEY));

        $this->assertSame('12.34', Num::toDecimal(1234, Num::MONEY));
        $this->assertSame('0.05', Num::toDecimal(5, Num::MONEY));
        $this->assertSame('-0.50', Num::toDecimal(-50, Num::MONEY));
        $this->assertSame('2.500', Num::toDecimal(2500, Num::QUANTITY));
        $this->assertSame('0.0001', Num::toDecimal(1, Num::COST));
    }

    public function test_bad_text_is_refused(): void
    {
        foreach (['abc', '1.2.3', '-', '.', '12a'] as $bad) {
            try {
                Num::toInt($bad, Num::MONEY);
                $this->fail("'{$bad}' should be refused");
            } catch (InvalidArgumentException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_line_totals_round_to_the_laari(): void
    {
        $this->assertSame(3125, Num::lineTotal(1250, 2500)); // MVR 12.50 × 2.5
        $this->assertSame(333, Num::lineTotal(1000, 333)); // MVR 10 × 0.333 kg = MVR 3.33
        $this->assertSame(1665, Num::lineTotal(5000, 333)); // MVR 50 × 0.333 kg = MVR 16.65 exactly
        $this->assertSame(416, Num::lineTotal(1250, 333)); // MVR 12.50 × 0.333 kg = 416.25 laari → 416
        $this->assertSame(418, Num::lineTotal(1250, 334)); // MVR 12.50 × 0.334 kg = 417.5 laari: half rounds up → 418
        $this->assertSame(1, Num::lineTotal(1, 500)); // 0.005 rounds up to a laari
        $this->assertSame(0, Num::lineTotal(1, 499));
        $this->assertSame(-3125, Num::lineTotal(-1250, 2500));
        $this->assertSame(3, Num::divideRounded(5, 2));
        $this->assertSame(-3, Num::divideRounded(-5, 2));
        $this->assertSame(-3, Num::divideRounded(5, -2));
    }

    public function test_split_adds_up_exactly(): void
    {
        $this->assertSame(['boat' => 400, 'captain' => 400, 'crew' => 200], Num::split(1000, ['boat' => 2, 'captain' => 2, 'crew' => 1]));
        // 100 laari in three equal shares: the leftover laari goes to the first
        $this->assertSame(['a' => 34, 'b' => 33, 'c' => 33], Num::split(100, ['a' => 1, 'b' => 1, 'c' => 1]));
        $this->assertSame(100, array_sum(Num::split(100, ['a' => 1, 'b' => 1, 'c' => 1])));
        // A loss divides the same way, negative
        $this->assertSame(['a' => -34, 'b' => -33, 'c' => -33], Num::split(-100, ['a' => 1, 'b' => 1, 'c' => 1]));
        // A zero weight gets nothing
        $this->assertSame(['a' => 0, 'b' => 1001], Num::split(1001, ['a' => 0, 'b' => 3]));
        foreach ([[], ['a' => 0], ['a' => -1, 'b' => 2]] as $bad) {
            try {
                Num::split(100, $bad);
                $this->fail('should be refused');
            } catch (InvalidArgumentException) {
                $this->assertTrue(true);
            }
        }
        // Many uneven weights still add up
        $weights = [3, 1, 1, 1, 1, 2, 2, 1];
        $this->assertSame(987654, array_sum(Num::split(987654, $weights)));
    }
}
