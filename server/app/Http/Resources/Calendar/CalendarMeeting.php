<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

use App\Support\Contract\Derived;
use App\Support\Contract\MayBeLeftOut;
use App\Support\PublicId;

/**
 * One meeting of an event, as the API gives it (docs/design.md EVT-15, EVT-25): its start and its end,
 * moments in UTC, the day it starts on where the organization is, which is the day the calendar lists it
 * under, and the areas it is held in, each with its part.
 */
final readonly class CalendarMeeting
{
    /**
     * @param  PublicId  $id  The meeting's id, kept when its time moves.
     * @param  \DateTimeInterface  $startsAt  Its start.
     * @param  \DateTimeInterface  $endsAt  Its end, later than its start.
     * @param  string  $day  The day it starts on in the organization's time zone, `Y-m-d`.
     * @param  ?int  $checkedInCount  How many people registered by name are checked in at it; left out for a caller who may not read the roster.
     * @param  ?int  $noShowCount  How many are marked no-shows at it; left out for a caller who may not read the roster.
     * @param  ?int  $guestsCheckedInCount  How many guests came with the people checked in at it; left out for a caller who may not read the roster.
     * @param  ?list<MeetingArea>  $areas  The areas it is held in, in the order named, each with its part; none for a place that is no area; left out of the short answer, which gives no place.
     */
    public function __construct(
        public PublicId $id,
        public \DateTimeInterface $startsAt,
        public \DateTimeInterface $endsAt,
        public string $day,
        #[MayBeLeftOut] #[Derived] public ?int $checkedInCount = null,
        #[MayBeLeftOut] #[Derived] public ?int $noShowCount = null,
        #[MayBeLeftOut] #[Derived] public ?int $guestsCheckedInCount = null,
        #[MayBeLeftOut] public ?array $areas = null,
    ) {}
}
