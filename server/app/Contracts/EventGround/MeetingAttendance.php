<?php

declare(strict_types=1);

namespace App\Contracts\EventGround;

/**
 * Which of an event's meetings hold attendance (docs/design.md EVT-9), as the registrations part answers it
 * to the events part, so a change of an event's meetings never removes one that has a check-in or a no-show
 * mark at it.
 */
interface MeetingAttendance
{
    /**
     * Of some meetings, those with a person checked in, arrived and waiting on the waiver, or marked a
     * no-show at it.
     *
     * @param  list<int>  $meetingKeys  The meetings' row keys.
     * @return list<int> The row keys of those that hold attendance, in the order given.
     */
    public function holdingAttendance(array $meetingKeys): array;
}
