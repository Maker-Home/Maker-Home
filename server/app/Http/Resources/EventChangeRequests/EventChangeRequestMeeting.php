<?php

declare(strict_types=1);

namespace App\Http\Resources\EventChangeRequests;

use App\Http\Resources\Calendar\MeetingArea;
use App\Support\Contract\MayBeLeftOut;

/**
 * One meeting as a request to move a class would have it (docs/design.md EVT-11, EVT-25): the meeting of
 * the class it moves, where it moves one, its start, its end where it was given, and the areas it would be
 * held in.
 */
final readonly class EventChangeRequestMeeting
{
    /**
     * @param  ?string  $meetingId  The meeting of the class it moves; left out for a new one.
     * @param  \DateTimeInterface  $startsAt  Its start.
     * @param  ?\DateTimeInterface  $endsAt  Its end; left out where it is the start and the class's length.
     * @param  list<MeetingArea>  $areas  The areas it would be held in, in the order named, each with its part; none for a place that is no area.
     */
    public function __construct(
        #[MayBeLeftOut] public ?string $meetingId,
        public \DateTimeInterface $startsAt,
        #[MayBeLeftOut] public ?\DateTimeInterface $endsAt,
        public array $areas,
    ) {}
}
