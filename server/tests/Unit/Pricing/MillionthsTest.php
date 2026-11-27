<?php

declare(strict_types=1);

namespace Tests\Unit\Pricing;

use App\Support\Memberships\Money;
use App\Support\Pricing\Millionths;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A share of an amount by a rate in millionths (the plan's decisions 15 and 16): rounded to the nearest
 * minor unit, half up, the same on either side of nothing, in whole numbers.
 */
final class MillionthsTest extends TestCase
{
    /**
     * Amounts, rates and the share each gives.
     *
     * @return array<string, array{int, int, int}>
     */
    public static function shares(): array
    {
        return [
            '7.5% of 10.00' => [1000, 75000, 75],
            'a half rounds up, not to even' => [1010, 50000, 51],
            'a half of an even cent rounds up' => [1030, 50000, 52],
            'below a half rounds down' => [1010, 60000, 61],
            'six tenths of a cent' => [10, 60000, 1],
            'four tenths of a cent' => [7, 60000, 0],
            'a credit mirrors the charge' => [-1010, 50000, -51],
            'nothing of anything' => [123456, 0, 0],
            'the whole' => [123456, 1_000_000, 123456],
            'a large amount stays exact' => [99_999_999_999, 75000, 7_500_000_000],
        ];
    }

    #[DataProvider('shares')]
    public function test_a_share_is_rounded_half_up_away_from_nothing(int $amount, int $millionths, int $share): void
    {
        $this->assertSame($share, Millionths::shareOf(new Money($amount, 'USD'), $millionths)->amount);
    }

    public function test_a_rate_past_the_whole_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Millionths::shareOf(new Money(100, 'USD'), 1_000_001);
    }

    public function test_a_rate_below_nothing_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Millionths::shareOf(new Money(100, 'USD'), -1);
    }
}
