<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

use App\Support\PublicId;

/**
 * One meeting of an event, as the API gives it (docs/design.md EVT-15): its start and its end, moments in
 * UTC, and the day it starts on where the organization is, which is the day the calendar lists it under.
 */
final readonly class CalendarMeeting
{
    /**
     * @param  PublicId  $id  The meeting's id, kept when its time moves.
     * @param  \DateTimeInterface  $startsAt  Its start.
     * @param  \DateTimeInterface  $endsAt  Its end, later than its start.
     * @param  string  $day  The day it starts on in the organization's time zone, `Y-m-d`.
     */
    public function __construct(
        public PublicId $id,
        public \DateTimeInterface $startsAt,
        public \DateTimeInterface $endsAt,
        public string $day,
    ) {}
}
