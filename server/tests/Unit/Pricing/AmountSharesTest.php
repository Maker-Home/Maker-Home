<?php

declare(strict_types=1);

namespace Tests\Unit\Pricing;

use App\Support\Pricing\AmountShares;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An amount off shared across lines (the plan's decision 15): in proportion to their prices, the odd minor
 * units to the largest line, between equals by the lines' own facts and then by position, and never past
 * a line's price.
 */
final class AmountSharesTest extends TestCase
{
    /**
     * Amounts, prices by position and the share each line is given.
     *
     * @return array<string, array{int, array<int, int>, array<int, int>}>
     */
    public static function shares(): array
    {
        return [
            'two equal seats share alike' => [1500, [0 => 1000, 1 => 1000], [0 => 750, 1 => 750]],
            'the odd unit to the larger line' => [2000, [0 => 5000, 1 => 2000], [0 => 1429, 1 => 571]],
            'the same, the other way round' => [2000, [0 => 2000, 1 => 5000], [0 => 571, 1 => 1429]],
            'the odd unit to the first of equals' => [1001, [0 => 1000, 1 => 1000], [0 => 501, 1 => 500]],
            'more than the prices gives every price' => [9000, [0 => 1000, 2 => 3000], [0 => 1000, 2 => 3000]],
            'what the largest cannot take goes to the next' => [102, [0 => 1, 1 => 1, 2 => 1, 3 => 100], [0 => 1, 1 => 1, 2 => 0, 3 => 100]],
            'positions are kept' => [300, [3 => 100, 7 => 200], [3 => 100, 7 => 200]],
        ];
    }

    /**
     * @param  array<int, int>  $prices
     * @param  array<int, int>  $expected
     */
    #[DataProvider('shares')]
    public function test_an_amount_is_shared_by_price_and_adds_up(int $amount, array $prices, array $expected): void
    {
        $shares = AmountShares::of($amount, $prices);

        $this->assertSame($expected, $shares);
        $this->assertSame(min($amount, array_sum($prices)), array_sum($shares));
        foreach ($prices as $position => $price) {
            $this->assertLessThanOrEqual($price, $shares[$position]);
        }
    }

    public function test_between_equal_prices_the_odd_unit_goes_by_the_lines_facts_and_not_by_position(): void
    {
        $this->assertSame([0 => 500, 1 => 501], AmountShares::of(1001, [0 => 1000, 1 => 1000], [0 => 'fee\nsampleB', 1 => 'fee\nsampleA']));
        $this->assertSame([0 => 501, 1 => 500], AmountShares::of(1001, [0 => 1000, 1 => 1000], [0 => 'fee\nsampleA', 1 => 'fee\nsampleB']));
        $this->assertSame([0 => 501, 1 => 500], AmountShares::of(1001, [0 => 1000, 1 => 1000], [0 => 'fee\nsampleA', 1 => 'fee\nsampleA']), 'The same facts go by position.');
        $this->assertSame([0 => 1429, 1 => 571], AmountShares::of(2000, [0 => 5000, 1 => 2000], [0 => 'fee\nsampleB', 1 => 'fee\nsampleA']), 'The larger line comes first whatever its facts.');
    }

    public function test_an_amount_of_nothing_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        AmountShares::of(0, [0 => 1000]);
    }

    public function test_a_line_with_no_price_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        AmountShares::of(100, [0 => 0]);
    }
}
