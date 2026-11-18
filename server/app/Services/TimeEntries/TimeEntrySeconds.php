<?php

declare(strict_types=1);

namespace App\Services\TimeEntries;

use App\Contracts\EventGround\ClassTimes;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\TimeEntries\EventTimeEntry;

/**
 * How long each instructor of a class taught it (docs/design.md INS-2, INS-4), worked out from the times
 * recorded and never stored: at each meeting, the stop recorded or else the scheduled end, less the start
 * recorded or else the scheduled start, never below nothing. In two statements, however many meetings and
 * people. While the migration that adds the table is pending, the scheduled times stand at every meeting.
 */
final readonly class TimeEntrySeconds implements ClassTimes
{
    /**
     * @param  TimeEntriesTable  $table  Whether the table of time entries is there yet.
     */
    public function __construct(private TimeEntriesTable $table) {}

    /**
     * The seconds each of some people taught the class.
     *
     * @param  Event  $event  The class.
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, int> By the people's row keys, every one given among them.
     */
    #[\Override]
    public function secondsTaught(Event $event, array $personKeys): array
    {
        $meetings = EventMeeting::query()->where('event_id', $event->id)->orderBy('id')->get()->all();
        $entries = [];
        if ($meetings !== [] && $personKeys !== [] && $this->table->isThere()) {
            foreach (EventTimeEntry::query()->whereIn('meeting_id', array_map(static fn (EventMeeting $meeting): int => $meeting->id, $meetings))->whereIn('person_id', $personKeys)->get()->all() as $entry) {
                $entries[$entry->meeting_id][$entry->person_id] = $entry;
            }
        }
        $seconds = [];
        foreach ($personKeys as $personKey) {
            $seconds[$personKey] = 0;
            foreach ($meetings as $meeting) {
                $entry = $entries[$meeting->id][$personKey] ?? null;
                $start = $entry === null ? $meeting->starts_at : $entry->started_at ?? $meeting->starts_at;
                $stop = $entry === null ? $meeting->ends_at : $entry->stopped_at ?? $meeting->ends_at;
                $seconds[$personKey] += max(0, $stop->getTimestamp() - $start->getTimestamp());
            }
        }

        return $seconds;
    }
}
