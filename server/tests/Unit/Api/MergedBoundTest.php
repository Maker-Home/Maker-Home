<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Support\Api\MergedBound;
use PHPUnit\Framework\TestCase;

/**
 * Where one source's items of a merged list's page begin (docs/design.md API-5): toward the older items,
 * from the newest everything passes, before a moment none at it, at or before a moment every one at it,
 * and after an item those at its moment whose key comes after it; each mirror lets through the newer
 * items in the same way, and sorts them oldest first.
 */
final class MergedBoundTest extends TestCase
{
    public function test_each_bound_and_its_mirror_let_through_the_items_they_say(): void
    {
        $moment = new \DateTimeImmutable('@1000000000.500000');
        $earlier = $moment->modify('-1 microsecond');
        $later = $moment->modify('+1 microsecond');

        // Each item: before the moment, at it with a lesser key, at it with the point's key, at it with a greater key, after it.
        $items = [[$earlier, 'm'], [$moment, 'a'], [$moment, 'm'], [$moment, 'z'], [$later, 'm']];
        $cases = [
            'newest' => [MergedBound::newest(), [true, true, true, true, true]],
            'before' => [MergedBound::before($moment), [true, false, false, false, false]],
            'atOrBefore' => [MergedBound::atOrBefore($moment), [true, true, true, true, false]],
            'afterLine' => [MergedBound::afterLine($moment, 'm'), [true, true, false, false, false]],
            'after' => [MergedBound::after($moment), [false, false, false, false, true]],
            'atOrAfter' => [MergedBound::atOrAfter($moment), [false, true, true, true, true]],
            'beforeLine' => [MergedBound::beforeLine($moment, 'm'), [false, false, false, true, true]],
        ];

        foreach ($cases as $name => [$bound, $expected]) {
            $this->assertSame($expected, array_map(static fn (array $item): bool => $bound->admits($item[0], $item[1]), $items), $name);
        }
        $this->assertSame([true, true, false], [MergedBound::afterLine($moment, 'm')->admitsMoment($earlier), MergedBound::afterLine($moment, 'm')->admitsMoment($moment), MergedBound::afterLine($moment, 'm')->admitsMoment($later)], 'By its moment alone, an item at the point\'s may pass.');
    }

    public function test_items_sort_newest_and_greatest_first_and_under_a_mirror_oldest_and_least_first(): void
    {
        $moment = new \DateTimeImmutable('@1000000000.500000');
        $items = [[$moment, 'a'], [$moment->modify('+1 second'), 'b'], [$moment, 'z'], [$moment->modify('-1 second'), 'c']];

        $sorted = static function (MergedBound $bound) use ($items): array {
            usort($items, static fn (array $one, array $other): int => $bound->compare($one[0], $one[1], $other[0], $other[1]));

            return array_column($items, 1);
        };

        $this->assertSame(['b', 'z', 'a', 'c'], $sorted(MergedBound::atOrBefore($moment)));
        $this->assertSame(['c', 'a', 'z', 'b'], $sorted(MergedBound::atOrAfter($moment)));
    }
}
