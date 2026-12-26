<?php

declare(strict_types=1);

namespace App\Http\Resources\Hours;

use App\Enums\SessionRequests\Weekday;
use App\Support\Contract\Example;
use App\Support\Hours\WeeklyHours;
use App\Support\Hours\WeeklyPeriod;

/**
 * One period of a plan's or an area's weekly hours, as the API gives it (ACC-16): the day, and
 * the times it opens and closes, in wall-clock time in the organization's time zone, as `HH:MM` in 24-hour
 * time. `24:00` is the end of the day, and a period past midnight is two, one on each day.
 */
#[Example(['dayOfWeek' => 'monday', 'opens' => '09:00', 'closes' => '22:00'])]
final readonly class HoursPeriod
{
    /**
     * @param  Weekday  $dayOfWeek  The day.
     * @param  string  $opens  When it opens, `00:00` to `23:59`.
     * @param  string  $closes  When it closes, after it opens, `00:01` to `24:00`.
     */
    public function __construct(
        public Weekday $dayOfWeek,
        public string $opens,
        public string $closes,
    ) {}

    /**
     * The answer for a period.
     *
     * @param  WeeklyPeriod  $period  The period.
     */
    public static function of(WeeklyPeriod $period): self
    {
        return new self($period->dayOfWeek, $period->opens(), $period->closes());
    }

    /**
     * The answers for every period of some hours, in their order: Monday first, then by the time each opens.
     *
     * @param  ?WeeklyHours  $hours  The hours; null for none.
     * @return list<self>
     */
    public static function list(?WeeklyHours $hours): array
    {
        return array_map(self::of(...), $hours?->all() ?? []);
    }
}
