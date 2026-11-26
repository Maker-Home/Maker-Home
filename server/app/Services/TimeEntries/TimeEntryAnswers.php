<?php

declare(strict_types=1);

namespace App\Services\TimeEntries;

use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\RecordReach;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Relationship;
use App\Http\Resources\Roles\PersonSummary;
use App\Http\Resources\TimeEntries\TimeEntry;
use App\Http\Resources\TimeEntries\TimeEntryCorrection;
use App\Http\Resources\TimeEntries\TimeEntryInstructor;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Models\TimeEntries\EventTimeEntry;
use App\Services\Events\EventInstructors;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Pagination\Cursor;

/**
 * The answers of time entries (docs/design.md INS-1, INS-2): one entry, and a class's entries, each worked
 * out from who teaches it and its meetings, with the row stored where one is. A class's list holds an entry
 * for each instructor at each meeting, in the meetings' order and then by name, whether or not a row is
 * stored, and the stored entry of a person since taken off the class, so no recorded time is lost from it.
 * The list is read in five statements whatever the class holds, and a sixth where an integration key
 * corrected an entry, and cut into pages after.
 */
final readonly class TimeEntryAnswers
{
    /** The name of the cursor's one value: how many entries the pages before held. */
    private const string OFFSET = 'timeEntriesBefore';

    /**
     * @param  EventInstructors  $instructors  Who teaches the class.
     * @param  CursorPager  $pager  Seals and opens the list's cursor.
     * @param  IntegrationKeyService  $keys  The id of a key that corrected an entry.
     * @param  RecordReach  $reach  Whether a reader reaches the class through teaching it.
     * @param  PermissionAnswer  $permissions  Whether a reader reads every class's times by a role.
     */
    public function __construct(
        private EventInstructors $instructors,
        private CursorPager $pager,
        private IntegrationKeyService $keys,
        private RecordReach $reach,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * The one person whose entries of a class a reader is given (docs/design.md INS-7): their own, for an
     * instructor who reaches the class only through teaching it, since another's times with the class's rate
     * are their pay; null for a reader given every instructor's.
     *
     * @param  Caller  $caller  Who reads the entries.
     * @param  Event  $event  The class.
     * @return ?string The person's public id; null for every instructor's.
     */
    public function onlyPersonOf(Caller $caller, Event $event): ?string
    {
        if (! in_array(Relationship::Instructor, $this->reach->reachedThrough($caller, [Permission::EventsTimeEntryView, Permission::EventsTimeEntryMineView], $event), true)) {
            return null;
        }
        if ($this->permissions->holdsForEveryRecord($caller, Permission::EventsTimeEntryView) === true) {
            return null;
        }

        // A caller reached through the relationship always names a person; one that did not would match none.
        return $caller->personId->value ?? '';
    }

    /**
     * One person's entry at one meeting as the class's list gives it, its row there; null where the list holds
     * none: the person neither teaches the class nor has a time stored at the meeting.
     *
     * @param  Event  $event  The class.
     * @param  EventMeeting  $meeting  The meeting, of the class.
     * @param  Person  $person  The person.
     */
    public function listed(Event $event, EventMeeting $meeting, Person $person): ?TimeEntry
    {
        $entry = EventTimeEntry::query()->where('meeting_id', $meeting->id)->where('person_id', $person->id)->first();
        $teaches = in_array($person->id, array_map(static fn (Person $one): int => $one->id, $this->instructors->of([$event])[$event->id] ?? []), true);

        return $entry === null && ! $teaches ? null : $this->one($meeting, $person, $entry);
    }

    /**
     * The answer of one person's entry at one meeting.
     *
     * @param  EventMeeting  $meeting  The meeting.
     * @param  Person  $person  The instructor.
     * @param  ?EventTimeEntry  $entry  Their row; null where none is stored.
     */
    public function one(EventMeeting $meeting, Person $person, ?EventTimeEntry $entry): TimeEntry
    {
        $event = Event::query()->whereKey($meeting->event_id)->firstOrFail();
        $corrector = $entry?->corrected_by_person_id === null ? null : Person::query()->whereKey($entry->corrected_by_person_id)->first();

        return self::answer($event, $meeting, $person, $entry, $corrector, $this->keys->publicIdOf($entry?->corrected_by_integration_key_id));
    }

    /**
     * The meeting of a class an id names; null where it names none of that class.
     *
     * @param  Event  $event  The class.
     * @param  string  $meetingId  The meeting's public id.
     */
    public function meetingOf(Event $event, string $meetingId): ?EventMeeting
    {
        return EventMeeting::query()->where('public_id', $meetingId)->where('event_id', $event->id)->first();
    }

    /**
     * One page of a class's entries, at every meeting or at one.
     *
     * @param  Event  $event  The class.
     * @param  ?EventMeeting  $meeting  The one meeting asked for, of the class; null for every one.
     * @param  PageRequest  $page  The page.
     * @param  ?string  $onlyPersonId  The public id of the one person whose entries are listed, for an
     *                                 instructor who reads their own; null for every instructor's.
     * @return Page<TimeEntry>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(Event $event, ?EventMeeting $meeting, PageRequest $page, ?string $onlyPersonId = null): Page|Refusal
    {
        $offset = 0;
        if ($page->cursor !== null) {
            $opened = $this->pager->open($page->cursor);
            $value = $opened?->toArray()[self::OFFSET] ?? null;
            if (! is_int($value) || $value < 0) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave out.']);
            }
            $offset = $value;
        }
        $all = $this->of($event, $meeting);
        if ($onlyPersonId !== null) {
            $all = array_values(array_filter($all, static fn (TimeEntry $entry): bool => $entry->instructor->id->value === $onlyPersonId));
        }
        $items = array_slice($all, $offset, $page->limit);
        $next = $offset + $page->limit < count($all) ? $this->pager->seal(new Cursor([self::OFFSET => $offset + $page->limit])) : null;

        return Page::counted($items, $next, $page, count($all));
    }

    /**
     * Every entry of a class, at every meeting or at one, in order.
     *
     * @param  Event  $event  The class.
     * @param  ?EventMeeting  $meeting  The one meeting; null for every one.
     * @return list<TimeEntry>
     */
    private function of(Event $event, ?EventMeeting $meeting): array
    {
        $meetings = $meeting !== null ? [$meeting] : EventMeeting::query()->where('event_id', $event->id)->orderBy('starts_at')->orderBy('id')->get()->all();
        $teaching = $this->instructors->of([$event])[$event->id] ?? [];
        $rows = $meetings === [] ? [] : EventTimeEntry::query()->whereIn('meeting_id', array_map(static fn (EventMeeting $one): int => $one->id, $meetings))->get()->all();
        $people = [];
        foreach ($teaching as $person) {
            $people[$person->id] = $person;
        }
        $wanted = [];
        foreach ($rows as $row) {
            $wanted[] = $row->person_id;
            if ($row->corrected_by_person_id !== null) {
                $wanted[] = $row->corrected_by_person_id;
            }
        }
        $missing = array_values(array_diff(array_unique($wanted), array_keys($people)));
        if ($missing !== []) {
            foreach (Person::query()->whereKey($missing)->get()->all() as $person) {
                $people[$person->id] = $person;
            }
        }
        $keys = $this->keys->publicIdsOf(array_values(array_map(static fn (EventTimeEntry $row): ?int => $row->corrected_by_integration_key_id, $rows)));
        $byMeeting = [];
        foreach ($rows as $row) {
            $byMeeting[$row->meeting_id][$row->person_id] = $row;
        }
        $teachingKeys = array_map(static fn (Person $person): int => $person->id, $teaching);
        $answers = [];
        foreach ($meetings as $one) {
            $stored = $byMeeting[$one->id] ?? [];
            $here = [];
            foreach (array_values(array_unique([...$teachingKeys, ...array_keys($stored)])) as $key) {
                if (isset($people[$key])) {
                    $here[] = $people[$key];
                }
            }
            usort($here, static fn (Person $a, Person $b): int => [$a->display_name, $a->id] <=> [$b->display_name, $b->id]);
            foreach ($here as $person) {
                $row = $stored[$person->id] ?? null;
                $corrector = $row?->corrected_by_person_id === null ? null : ($people[$row->corrected_by_person_id] ?? null);
                $answers[] = self::answer($event, $one, $person, $row, $corrector, $row?->corrected_by_integration_key_id === null ? null : ($keys[$row->corrected_by_integration_key_id] ?? null));
            }
        }

        return $answers;
    }

    /**
     * The answer of an entry.
     *
     * @param  Event  $event  The class.
     * @param  EventMeeting  $meeting  The meeting.
     * @param  Person  $person  The instructor.
     * @param  ?EventTimeEntry  $entry  Their row; null where none is stored.
     * @param  ?Person  $corrector  Who made the last correction; null where none was made, or a key made it.
     * @param  ?PublicId  $correctorKey  The integration key that made the last correction; null where none did.
     */
    private static function answer(Event $event, EventMeeting $meeting, Person $person, ?EventTimeEntry $entry, ?Person $corrector, ?PublicId $correctorKey): TimeEntry
    {
        $correction = $entry === null || $entry->correction_reason === null || $entry->corrected_at === null ? null
            : new TimeEntryCorrection($entry->correction_reason, $entry->corrected_at, $corrector === null ? null : PersonSummary::of($corrector), $correctorKey);

        return new TimeEntry(
            $event->publicId(),
            $meeting->publicId(),
            TimeEntryInstructor::of($person),
            $meeting->starts_at,
            $meeting->ends_at,
            $entry?->started_at,
            $entry?->stopped_at,
            $correction,
        );
    }
}
