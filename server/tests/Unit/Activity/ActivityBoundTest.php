<?php

declare(strict_types=1);

namespace Tests\Unit\Activity;

use App\Support\Activity\ActivityBound;
use App\Support\PublicId;
use PHPUnit\Framework\TestCase;

/**
 * Where one source's lines of a page begin (docs/design.md ADM-2, API-5): from the newest everything
 * passes; before a moment none at it; at or before a moment every one at it; after a line, every one at
 * its moment passes by its moment alone, since only the source knows its own order.
 */
final class ActivityBoundTest extends TestCase
{
    public function test_each_bound_lets_through_the_moments_it_says(): void
    {
        $moment = new \DateTimeImmutable('@1000000000.500000');
        $earlier = $moment->modify('-1 microsecond');
        $later = $moment->modify('+1 microsecond');
        $id = PublicId::fromBits(str_repeat("\x01", 16));

        $cases = [
            'newest' => [ActivityBound::newest(), [true, true, true]],
            'before' => [ActivityBound::before($moment), [true, false, false]],
            'atOrBefore' => [ActivityBound::atOrBefore($moment), [true, true, false]],
            'afterLine' => [ActivityBound::afterLine($moment, $id), [true, true, false]],
        ];

        foreach ($cases as $name => [$bound, $expected]) {
            $this->assertSame($expected, [$bound->admitsMoment($earlier), $bound->admitsMoment($moment), $bound->admitsMoment($later)], $name);
        }
        $this->assertSame($id, ActivityBound::afterLine($moment, $id)->afterRecordId);
        $this->assertNull(ActivityBound::atOrBefore($moment)->afterRecordId);
        $this->assertNull(ActivityBound::newest()->moment);
    }
}
