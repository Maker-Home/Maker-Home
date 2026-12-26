<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

use App\Http\Resources\Reference;
use App\Support\Contract\Example;
use App\Support\Contract\References;

/**
 * A time an area is taken by a private use, which a calendar shows as taken, with nothing of the session
 * (EVT-26): the area, by its id and name, and the start and end it is held for, moments in UTC,
 * with the day it starts on where the organization is. It names no session, program or person.
 */
#[Example(['startsAt' => '2030-05-12T14:00:00Z', 'endsAt' => '2030-05-12T17:00:00Z', 'day' => '2030-05-12'])]
final readonly class AreaBusyTime
{
    /**
     * @param  Reference  $area  The area taken.
     * @param  \DateTimeInterface  $startsAt  When it is taken from.
     * @param  \DateTimeInterface  $endsAt  When it is free again, later than its start.
     * @param  string  $day  The day it starts on in the organization's time zone, `Y-m-d`, the day a calendar shows it under.
     */
    public function __construct(
        #[References('area')] public Reference $area,
        public \DateTimeInterface $startsAt,
        public \DateTimeInterface $endsAt,
        public string $day,
    ) {}
}
