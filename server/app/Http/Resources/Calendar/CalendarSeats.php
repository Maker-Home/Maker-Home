<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

use App\Enums\Events\EventSeatsStanding;

/**
 * How an event's seats stand, as the server works it out (docs/design.md EVT-6): its limit, the seats left,
 * which are the limit less the seats taken and never below none, and how they stand. A limit counts the
 * people who attend, never an instructor.
 */
final readonly class CalendarSeats
{
    /**
     * @param  ?int  $limit  How many people may attend; null for no limit, or where nobody registers here.
     * @param  ?int  $left  The seats left; null where there is no limit.
     * @param  EventSeatsStanding  $standing  How they stand.
     */
    public function __construct(
        public ?int $limit,
        public ?int $left,
        public EventSeatsStanding $standing,
    ) {}
}
