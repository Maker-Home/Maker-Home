<?php

declare(strict_types=1);

namespace App\Http\Resources\Hardware;

use App\Http\Resources\Calendar\CalendarMeeting;
use App\Support\Contract\MayBeLeftOut;
use App\Support\PublicId;

/**
 * The event a piece of hardware reaches now (docs/design.md HW-11, HW-7): a check-in tablet pointed at a
 * class whose window has not closed, named by the event's id and its title. Worked out at each read, so a
 * tablet learns at its next call that it is idle once the class's window ends.
 *
 * The tablet's own read of itself also gives what its screen needs to check people in, and nothing more:
 * the class's meetings, each by its id, start and end, and when check-in opens and closes at the meeting
 * on now or next. It is given them for its own class, a private one included, and every other read of the
 * hardware leaves them out.
 */
final readonly class HardwarePointedAt
{
    /**
     * @param  PublicId  $eventId  The event's id.
     * @param  string  $title  The event's title, which the tablet shows.
     * @param  ?list<CalendarMeeting>  $meetings  The class's meetings, the first first, without counts. Given only to the tablet's own read of itself, and left out of every other read.
     * @param  ?HardwareCheckInWindow  $checkIn  The meeting the tablet checks people in at now, and when check-in at it opens and closes. Given only to the tablet's own read of itself, and left out of every other read.
     */
    public function __construct(
        public PublicId $eventId,
        public string $title,
        #[MayBeLeftOut] public ?array $meetings = null,
        #[MayBeLeftOut] public ?HardwareCheckInWindow $checkIn = null,
    ) {}
}
