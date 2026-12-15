<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Enums\SessionRequests\Weekday;
use App\Support\Hours\WeeklyHours;

/**
 * The weekly hours of a sample plan or area, from the periods the set words give.
 */
final readonly class SampleHours
{
    /**
     * The hours of some periods.
     *
     * @param  list<array{0: string, 1: string, 2: string}>  $periods  Each period as its day, when it opens and when it closes.
     *
     * @throws \LogicException When the periods are refused.
     */
    public static function of(array $periods): WeeklyHours
    {
        $hours = WeeklyHours::check(array_map(static fn (array $period): array => ['dayOfWeek' => Weekday::from($period[0]), 'opens' => $period[1], 'closes' => $period[2]], $periods));
        if (! $hours instanceof WeeklyHours) {
            throw new \LogicException("The sample hours were refused: {$hours->devMessage}");
        }

        return $hours;
    }
}
