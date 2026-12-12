<?php

declare(strict_types=1);

namespace App\Services\TimeEntries;

use App\Contracts\Events\MeetingRemoval;
use App\Models\TimeEntries\EventTimeEntry;

/**
 * The time entries of a meeting that is removed from its class, or moved to another start (docs/design.md
 * INS-2, EVT-15, EVT-11): each is removed through the audit path, inside the transaction that removes or
 * moves the meeting, so the trail keeps the times it had. A meeting whose start stays, or a class that is
 * canceled, keeps its entries. While the migration
 * that adds the table is pending, there is nothing to remove, and the meeting is removed as before.
 */
final readonly class TimeEntryMeetingRemoval implements MeetingRemoval
{
    /**
     * @param  TimeEntriesTable  $table  Whether the table of time entries is there yet.
     */
    public function __construct(private TimeEntriesTable $table) {}

    /**
     * Remove each entry of the meeting.
     *
     * @param  int  $meetingKey  The meeting's row key.
     */
    #[\Override]
    public function deleteForMeeting(int $meetingKey): void
    {
        if (! $this->table->isThere()) {
            return;
        }
        foreach (EventTimeEntry::query()->where('meeting_id', $meetingKey)->orderBy('id')->lockForUpdate()->get()->all() as $entry) {
            $entry->delete();
        }
    }
}
