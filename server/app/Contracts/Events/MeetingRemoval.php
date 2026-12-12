<?php

declare(strict_types=1);

namespace App\Contracts\Events;

/**
 * What goes with a meeting that is removed from an event, or moved to another start (docs/design.md
 * EVT-15, INS-2), as the time entries part answers it to the events part: the times each instructor
 * started and stopped that meeting are removed first, in the same transaction and through the audit path,
 * so nothing is left pointing at a meeting that is gone, no start pressed for the old time counts toward
 * the new one, and the trail shows what was there. A meeting whose start stays, its end moved or not,
 * keeps them.
 */
interface MeetingRemoval
{
    /**
     * Remove what is recorded of a meeting about to be removed or given another start.
     *
     * @param  int  $meetingKey  The meeting's row key.
     */
    public function deleteForMeeting(int $meetingKey): void;
}
