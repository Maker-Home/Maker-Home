<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

use App\Http\Resources\Areas\AreaSummary;

/**
 * A time an area is taken by a private use, which a calendar shows as taken, with nothing of the event
 * (docs/design.md EVT-26): the area, by its id and name, and one meeting's start and end, moments in UTC,
 * with the day it starts on where the organization is. It names no event, meeting, course or person.
 */
final readonly class AreaBusyTime
{
    /**
     * @param  AreaSummary  $area  The area taken.
     * @param  \DateTimeInterface  $startsAt  When it is taken from.
     * @param  \DateTimeInterface  $endsAt  When it is free again, later than its start.
     * @param  string  $day  The day it starts on in the organization's time zone, `Y-m-d`, the day a calendar shows it under.
     */
    public function __construct(
        public AreaSummary $area,
        public \DateTimeInterface $startsAt,
        public \DateTimeInterface $endsAt,
        public string $day,
    ) {}
}
