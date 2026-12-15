<?php

declare(strict_types=1);

namespace App\Services\TimeEntries;

use App\Contracts\Sessions\TaughtTimes;
use App\Models\Sessions\Session;
use App\Models\TimeEntries\TimeEntry;

/**
 * How long each instructor of a class taught it (docs/design.md INS-2, INS-4), worked out from the times
 * recorded and never stored: the stop recorded or else the scheduled end, less the start recorded or else
 * the scheduled start, never below nothing. In two statements, however many classes and people. While the
 * migration that adds the table is pending, the scheduled times stand.
 */
final readonly class TimeEntrySeconds implements TaughtTimes
{
    /**
     * @param  TimeEntriesTable  $table  Whether the table of time entries is there yet.
     */
    public function __construct(private TimeEntriesTable $table) {}

    /**
     * The seconds each of some people taught the class.
     *
     * @param  Session  $session  The class.
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, int> By the people's row keys, every one given among them.
     */
    #[\Override]
    public function getSecondsTaught(Session $session, array $personKeys): array
    {
        return $this->getSecondsTaughtByClass([$session->id => $personKeys])[$session->id];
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
        $sessions = Session::query()->whereKey(array_keys($personKeys))->get()->keyBy('id')->all();
        $entries = $this->entriesOf(array_keys($personKeys), array_values(array_unique(array_merge([], ...array_values($personKeys)))));
        $seconds = [];
        foreach ($personKeys as $sessionKey => $people) {
            $seconds[$sessionKey] = [];
            $session = $sessions[$sessionKey] ?? null;
            foreach ($people as $personKey) {
                if ($session === null) {
                    $seconds[$sessionKey][$personKey] = 0;

                    continue;
                }
                $entry = $entries[$sessionKey][$personKey] ?? null;
                $start = $entry->started_at ?? $session->starts_at;
                $stop = $entry->stopped_at ?? $session->ends_at;
                $seconds[$sessionKey][$personKey] = max(0, $stop->getTimestamp() - $start->getTimestamp());
            }
        }

        return $seconds;
    }

    /**
     * Of some classes and the people who teach each, those whose start or whose stop was not recorded, in
     * one statement.
     *
     * @param  array<int, list<int>>  $personKeys  The people of each class, by the classes' row keys.
     * @return array<int, list<int>> By the classes' row keys, the people given with a time not recorded.
     */
    #[\Override]
    public function listNotRecordedByClass(array $personKeys): array
    {
        $entries = $this->entriesOf(array_keys($personKeys), array_values(array_unique(array_merge([], ...array_values($personKeys)))));
        $missing = [];
        foreach ($personKeys as $sessionKey => $people) {
            foreach ($people as $personKey) {
                $entry = $entries[$sessionKey][$personKey] ?? null;
                if ($entry?->started_at === null || $entry->stopped_at === null) {
                    $missing[$sessionKey][] = $personKey;
                }
            }
        }

        return $missing;
    }

    /**
     * The entries of some people at some classes, in one statement; none while the table is not there.
     *
     * @param  list<int>  $sessionKeys  The classes' row keys.
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, array<int, TimeEntry>> By the classes' row keys, then by the people's.
     */
    private function entriesOf(array $sessionKeys, array $personKeys): array
    {
        $entries = [];
        if ($sessionKeys !== [] && $personKeys !== [] && $this->table->isThere()) {
            foreach (TimeEntry::query()->whereIn('session_id', $sessionKeys)->whereIn('person_id', $personKeys)->get()->all() as $entry) {
                $entries[$entry->session_id][$entry->person_id] = $entry;
            }
        }

        return $entries;
    }
}
