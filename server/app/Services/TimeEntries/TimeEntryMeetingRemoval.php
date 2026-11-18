<?php

declare(strict_types=1);

namespace App\Services\TimeEntries;

use App\Contracts\EventGround\MeetingRemoval;
use App\Models\TimeEntries\EventTimeEntry;

/**
 * The time entries of a meeting that is removed from its class (docs/design.md INS-2, EVT-15): each is
 * removed through the audit path, inside the transaction that removes the meeting, so the trail keeps the
 * times it had. A meeting that moves, or a class that is canceled, keeps its entries.
 */
final readonly class TimeEntryMeetingRemoval implements MeetingRemoval
{
    /**
     * Remove each entry of the meeting.
     *
     * @param  int  $meetingKey  The meeting's row key.
     */
    #[\Override]
    public function removing(int $meetingKey): void
    {
        foreach (EventTimeEntry::query()->where('meeting_id', $meetingKey)->orderBy('id')->lockForUpdate()->get()->all() as $entry) {
            $entry->delete();
        }
    }
}
