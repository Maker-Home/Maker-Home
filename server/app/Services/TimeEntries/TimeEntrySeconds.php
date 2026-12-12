<?php

declare(strict_types=1);

namespace App\Services\TimeEntries;

use App\Contracts\Events\ClassTimes;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\TimeEntries\EventTimeEntry;

/**
 * How long each instructor of a class taught it (docs/design.md INS-2, INS-4), worked out from the times
 * recorded and never stored: at each meeting, the stop recorded or else the scheduled end, less the start
 * recorded or else the scheduled start, never below nothing. In two statements, however many classes,
 * meetings and people. While the migration that adds the table is pending, the scheduled times stand at every meeting.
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
    public function getSecondsTaught(Event $event, array $personKeys): array
    {
        return $this->getSecondsTaughtByClass([$event->id => $personKeys])[$event->id];
    }

    /**
     * The seconds each of some people taught each of some classes, in two statements.
     *
     * @param  array<int, list<int>>  $personKeys  The people of each class, by the classes' row keys.
     * @return array<int, array<int, int>> By the classes' row keys, then by the people's, every one given.
     */
    #[\Override]
    public function getSecondsTaughtByClass(array $personKeys): array
    {
        if ($personKeys === []) {
            return [];
        }
        $meetings = [];
        foreach (EventMeeting::query()->whereIn('event_id', array_keys($personKeys))->orderBy('id')->get()->all() as $meeting) {
            $meetings[$meeting->event_id][] = $meeting;
        }
        $entries = $this->entriesOf(array_merge([], ...array_values($meetings)), array_values(array_unique(array_merge([], ...array_values($personKeys)))));
        $seconds = [];
        foreach ($personKeys as $eventKey => $people) {
            $seconds[$eventKey] = [];
            foreach ($people as $personKey) {
                $seconds[$eventKey][$personKey] = 0;
                foreach ($meetings[$eventKey] ?? [] as $meeting) {
                    $entry = $entries[$meeting->id][$personKey] ?? null;
                    $start = $entry === null ? $meeting->starts_at : $entry->started_at ?? $meeting->starts_at;
                    $stop = $entry === null ? $meeting->ends_at : $entry->stopped_at ?? $meeting->ends_at;
                    $seconds[$eventKey][$personKey] += max(0, $stop->getTimestamp() - $start->getTimestamp());
                }
            }
        }

        return $seconds;
    }

    /**
     * Of some meetings and the people who teach each, those whose start or whose stop was not recorded,
     * in one statement.
     *
     * @param  array<int, list<int>>  $personKeys  The people of each meeting, by the meetings' row keys.
     * @return array<int, list<int>> By the meetings' row keys, the people given with a time not recorded.
     */
    #[\Override]
    public function listNotRecordedByMeeting(array $personKeys): array
    {
        $meetings = $personKeys === [] ? [] : array_values(EventMeeting::query()->whereKey(array_keys($personKeys))->orderBy('id')->get()->all());
        $entries = $this->entriesOf($meetings, array_values(array_unique(array_merge([], ...array_values($personKeys)))));
        $missing = [];
        foreach ($personKeys as $meetingKey => $people) {
            foreach ($people as $personKey) {
                $entry = $entries[$meetingKey][$personKey] ?? null;
                if ($entry?->started_at === null || $entry->stopped_at === null) {
                    $missing[$meetingKey][] = $personKey;
                }
            }
        }

        return $missing;
    }

    /**
     * The entries of some people at some meetings, in one statement; none while the table is not there.
     *
     * @param  list<EventMeeting>  $meetings  The meetings.
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, array<int, EventTimeEntry>> By the meetings' row keys, then by the people's.
     */
    private function entriesOf(array $meetings, array $personKeys): array
    {
        $entries = [];
        if ($meetings !== [] && $personKeys !== [] && $this->table->isThere()) {
            foreach (EventTimeEntry::query()->whereIn('meeting_id', array_map(static fn (EventMeeting $meeting): int => $meeting->id, $meetings))->whereIn('person_id', $personKeys)->get()->all() as $entry) {
                $entries[$entry->meeting_id][$entry->person_id] = $entry;
            }
        }

        return $entries;
    }
}
