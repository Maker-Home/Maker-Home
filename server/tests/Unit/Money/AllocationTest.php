<?php

declare(strict_types=1);

namespace Tests\Unit\Money;

use App\Support\Memberships\Money;
use App\Support\Money\Allocation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An amount divided among parts (docs/codingStandards.md, Database and data): by weight, rounded down, the
 * units left over in the order stated, up to each part's limit or one each where none is stated, nothing to
 * a part of no weight; and what no allocation can be made of, refused.
 */
final class AllocationTest extends TestCase
{
    /**
     * An amount, weights, the order, limits and each part's share.
     *
     * @return array<string, array{int, array<array-key, int>, list<array-key>, ?array<array-key, int>, array<array-key, int>}>
     */
    public static function allocations(): array
    {
        return [
            'evenly' => [900, [1 => 1, 2 => 1, 3 => 1], [1, 2, 3], null, [1 => 300, 2 => 300, 3 => 300]],
            'one unit each, in the order stated' => [1000, [1 => 1, 2 => 1, 3 => 1], [3, 1, 2], null, [1 => 333, 2 => 333, 3 => 334]],
            'two units, the first two in the order' => [1001, [7 => 1, 4 => 1, 9 => 1], [4, 7, 9], null, [7 => 334, 4 => 334, 9 => 333]],
            'a part of no weight is given nothing' => [101, [1 => 0, 2 => 50, 3 => 50], [1, 2, 3], null, [1 => 0, 2 => 51, 3 => 50]],
            'with limits, the left over all to the first up to its limit' => [2000, ['a' => 5000, 'b' => 2000], ['a', 'b'], ['a' => 5000, 'b' => 2000], ['a' => 1429, 'b' => 571]],
            'with limits, past a full part to the next' => [10, ['a' => 1, 'b' => 1, 'c' => 1], ['a', 'b', 'c'], ['a' => 3, 'b' => 5, 'c' => 5], ['a' => 3, 'b' => 4, 'c' => 3]],
            'more than the limits gives the limits' => [9000, [0 => 1000, 2 => 3000], [2, 0], [0 => 1000, 2 => 3000], [0 => 1000, 2 => 3000]],
            'a rounded-down share above its limit is held to it' => [50, ['a' => 1, 'b' => 1], ['b', 'a'], ['a' => 1, 'b' => 100], ['a' => 1, 'b' => 49]],
            'nothing to divide' => [0, [1 => 3, 2 => 0], [2, 1], null, [1 => 0, 2 => 0]],
            'nothing among parts of no weight' => [0, [1 => 0], [1], null, [1 => 0]],
        ];
    }

    /**
     * @param  array<array-key, int>  $weights  The weights.
     * @param  list<array-key>  $order  The order.
     * @param  ?array<array-key, int>  $limits  The limits.
     * @param  array<array-key, int>  $shares  The shares expected.
     */
    #[DataProvider('allocations')]
    public function test_an_amount_is_divided_by_weight_and_the_left_over_in_order(int $amount, array $weights, array $order, ?array $limits, array $shares): void
    {
        $parts = Allocation::of(new Money($amount, 'EUR'), $weights, $order, $limits);

        $this->assertSame($shares, array_map(static fn (Money $part): int => $part->amount, $parts));
        $this->assertSame(array_keys($weights), array_keys($parts));
        foreach ($parts as $part) {
            $this->assertSame('EUR', $part->currency);
        }
    }

    /**
     * What no allocation can be made of.
     *
     * @return array<string, array{int, array<array-key, int>, list<array-key>, ?array<array-key, int>}>
     */
    public static function refused(): array
    {
        return [
            'an amount below nothing' => [-1, [1 => 1], [1], null],
            'a weight below nothing' => [10, [1 => 2, 2 => -1], [1, 2], null],
            'a limit below nothing' => [10, [1 => 1], [1], [1 => -1]],
            'an order that leaves a part out' => [10, [1 => 1, 2 => 1], [1], null],
            'an order that names a part twice' => [10, [1 => 1, 2 => 1], [1, 1, 2], null],
            'an order that names another' => [10, [1 => 1, 2 => 1], [1, 3], null],
            'limits that leave a part out' => [10, [1 => 1, 2 => 1], [1, 2], [1 => 5]],
            'an amount with no weight to go by' => [10, [1 => 0, 2 => 0], [1, 2], null],
            'weights too large to add up' => [10, [1 => PHP_INT_MAX, 2 => 1], [1, 2], null],
        ];
    }

    /**
     * @param  array<array-key, int>  $weights  The weights.
     * @param  list<array-key>  $order  The order.
     * @param  ?array<array-key, int>  $limits  The limits.
     */
    #[DataProvider('refused')]
    public function test_what_no_allocation_can_be_made_of_is_refused(int $amount, array $weights, array $order, ?array $limits): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Allocation::of(new Money($amount, 'EUR'), $weights, $order, $limits);
    }
}
