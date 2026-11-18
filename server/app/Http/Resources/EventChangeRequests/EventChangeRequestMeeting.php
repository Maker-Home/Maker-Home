<?php

declare(strict_types=1);

namespace App\Http\Resources\EventChangeRequests;

use App\Support\Contract\MayBeLeftOut;

/**
 * One meeting as a request to move a class would have it (docs/design.md EVT-11): the meeting of the class
 * it moves, where it moves one, its start, and its end where it was given.
 */
final readonly class EventChangeRequestMeeting
{
    /**
     * @param  ?string  $meetingId  The meeting of the class it moves; left out for a new one.
     * @param  \DateTimeInterface  $startsAt  Its start.
     * @param  ?\DateTimeInterface  $endsAt  Its end; left out where it is the start and the class's length.
     */
    public function __construct(
        #[MayBeLeftOut] public ?string $meetingId,
        public \DateTimeInterface $startsAt,
        #[MayBeLeftOut] public ?\DateTimeInterface $endsAt,
    ) {}
}
