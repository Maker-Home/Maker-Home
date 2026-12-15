<?php

declare(strict_types=1);

namespace Tests\Unit\InstructorPay;

use App\Services\InstructorPay\EarningFigures;
use App\Support\Memberships\Money;
use PHPUnit\Framework\TestCase;

/**
 * A session's earnings divided among its instructors by their percents (docs/design.md INS-3,
 * {@see EarningFigures::divided()}): in proportion to the percents, whatever they total, and the parts
 * always add up to the whole, the units left over one each to the lowest row keys.
 */
final class EarningsDividedTest extends TestCase
{
    public function test_percents_that_do_not_total_a_hundred_divide_the_whole_in_proportion_and_add_up_to_it(): void
    {
        $this->assertSame([1 => 600, 2 => 400], self::divided(1000, [1 => 30, 2 => 20]), 'Fifty percent in all divides the whole, not half of it.');
        $this->assertSame([1 => 500, 2 => 500], self::divided(1000, [1 => 60, 2 => 60]), 'A hundred and twenty percent in all divides the whole, no more.');
        $this->assertSame([1 => 34, 2 => 33, 3 => 33], self::divided(100, [3 => 33, 1 => 33, 2 => 33]), 'The unit left over goes to the lowest row key.');
        $this->assertSame([1 => 0, 2 => 0], self::divided(1000, [1 => 0, 2 => 0]), 'Where nobody has a percent, every part is nothing.');
    }

    /**
     * The parts of a whole in USD by row key, in the order of the keys.
     *
     * @param  int  $whole  The whole, in minor units.
     * @param  array<int, int>  $percents  Each percent by row key.
     * @return array<int, int>
     */
    private static function divided(int $whole, array $percents): array
    {
        $parts = array_map(static fn (Money $part): int => $part->amount, EarningFigures::divided(new Money($whole, 'USD'), $percents));
        ksort($parts);

        return $parts;
    }
}
