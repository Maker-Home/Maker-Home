<?php

declare(strict_types=1);

namespace App\Services\TimeEntries;

use App\Contracts\Authorizer;
use App\Contracts\Permissions\RecordAuthorization;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Relationship;
use App\Http\Resources\Reference;
use App\Http\Resources\TimeEntries\TimeEntry as TimeEntryResource;
use App\Http\Resources\TimeEntries\TimeEntryCorrection;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Models\TimeEntries\TimeEntry;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Sessions\SessionInstructors;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * The answers of time entries (docs/design.md INS-1, INS-2): one entry, and a class's entries, each worked
 * out from who teaches it and its start and end, with the row stored where one is. A class's list holds an
 * entry for each instructor, by name, whether or not a row is stored, and the stored entry of a person since
 * taken off the class, so no recorded time is lost from it. The list is read in a few statements whatever
 * the class holds, and one more where an integration key corrected an entry, and cut into pages after.
 */
final readonly class TimeEntryResources
{
    /**
     * @param  SessionInstructors  $instructors  Who teaches the class.
     * @param  CursorPager  $pager  Pages the list.
     * @param  IntegrationKeyService  $keys  The id of a key that corrected an entry.
     * @param  RecordAuthorization  $authorization  Whether a reader reaches the class through teaching it.
     * @param  Authorizer  $permissions  Whether a reader reads every session's times by a role.
     */
    public function __construct(
        private SessionInstructors $instructors,
        private CursorPager $pager,
        private IntegrationKeyService $keys,
        private RecordAuthorization $authorization,
        private Authorizer $permissions,
    ) {}

    /**
     * The one person whose entries of a class a reader is given (docs/design.md INS-7): their own, for an
     * instructor who reaches the class only through teaching it, since another's times with the class's rate
     * are their pay; null for a reader given every instructor's.
     *
     * @param  Caller  $caller  Who reads the entries.
     * @param  Session  $session  The class.
     * @return ?string The person's public id; null for every instructor's.
     */
    public function onlyPersonOf(Caller $caller, Session $session): ?string
    {
        if (! in_array(Relationship::Instructor, $this->authorization->listGrantingRelationships($caller, [Permission::EventsTimeEntryView, Permission::EventsTimeEntryMineView], $session), true)) {
            return null;
        }
        if ($this->permissions->checkAllRecords($caller, Permission::EventsTimeEntryView) === true) {
            return null;
        }

        // A caller reached through the relationship always names a person; one that did not would match none.
        return $caller->personId->value ?? '';
    }

    /**
     * One person's entry at a class as the class's list gives it, its row there; null where the list holds
     * none: the person neither teaches the class nor has a time stored at it.
     *
     * @param  Session  $session  The class.
     * @param  Person  $person  The person.
     */
    public function listed(Session $session, Person $person): ?TimeEntryResource
    {
        $entry = TimeEntry::query()->where('session_id', $session->id)->where('person_id', $person->id)->first();
        $teaches = in_array($person->id, array_map(static fn (Person $one): int => $one->id, $this->instructors->of([$session])[$session->id] ?? []), true);

        return $entry === null && ! $teaches ? null : $this->one($session, $person, $entry);
    }

    /**
     * The answer of one person's entry at a class.
     *
     * @param  Session  $session  The class.
     * @param  Person  $person  The instructor.
     * @param  ?TimeEntry  $entry  Their row; null where none is stored.
     */
    public function one(Session $session, Person $person, ?TimeEntry $entry): TimeEntryResource
    {
        $corrector = $entry?->corrected_by_person_id === null ? null : Person::query()->whereKey($entry->corrected_by_person_id)->first();

        return self::getResource($session, $person, $entry, $corrector, $this->keys->referenceOf($entry?->corrected_by_integration_key_id));
    }

    /**
     * One page of a class's entries.
     *
     * @param  Session  $session  The class.
     * @param  PageRequest  $page  The page.
     * @param  ?string  $onlyPersonId  The public id of the one person whose entries are listed, for an
     *                                 instructor who reads their own; null for every instructor's.
     * @return Page<TimeEntryResource>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Session $session, PageRequest $page, ?string $onlyPersonId = null): Page|Refusal
    {
        $all = $this->of($session);
        if ($onlyPersonId !== null) {
            $all = array_values(array_filter($all, static fn (TimeEntryResource $entry): bool => $entry->instructor->id->value === $onlyPersonId));
        }

        return $this->pager->slice($all, $page, static fn (TimeEntryResource $entry): string => $entry->instructor->id->value, boundTo: 'timeEntries');
    }

    /**
     * Every entry of a class, by name.
     *
     * @param  Session  $session  The class.
     * @return list<TimeEntryResource>
     */
    private function of(Session $session): array
    {
        $teaching = $this->instructors->of([$session])[$session->id] ?? [];
        $rows = TimeEntry::query()->where('session_id', $session->id)->get()->all();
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
        $keys = $this->keys->referencesOf(array_values(array_map(static fn (TimeEntry $row): ?int => $row->corrected_by_integration_key_id, $rows)));
        $stored = [];
        foreach ($rows as $row) {
            $stored[$row->person_id] = $row;
        }
        $teachingKeys = array_map(static fn (Person $person): int => $person->id, $teaching);
        $here = [];
        foreach (array_values(array_unique([...$teachingKeys, ...array_keys($stored)])) as $key) {
            if (isset($people[$key])) {
                $here[] = $people[$key];
            }
        }
        usort($here, static fn (Person $a, Person $b): int => [$a->display_name, $a->id] <=> [$b->display_name, $b->id]);
        $resources = [];
        foreach ($here as $person) {
            $row = $stored[$person->id] ?? null;
            $corrector = $row?->corrected_by_person_id === null ? null : ($people[$row->corrected_by_person_id] ?? null);
            $resources[] = self::getResource($session, $person, $row, $corrector, $row?->corrected_by_integration_key_id === null ? null : ($keys[$row->corrected_by_integration_key_id] ?? null));
        }

        return $resources;
    }

    /**
     * The answer of an entry.
     *
     * @param  Session  $session  The class.
     * @param  Person  $person  The instructor.
     * @param  ?TimeEntry  $entry  Their row; null where none is stored.
     * @param  ?Person  $corrector  Who made the last correction; null where none was made, or a key made it.
     * @param  ?Reference  $correctorKey  The integration key that made the last correction; null where none did.
     */
    private static function getResource(Session $session, Person $person, ?TimeEntry $entry, ?Person $corrector, ?Reference $correctorKey): TimeEntryResource
    {
        $correction = $entry === null || $entry->correction_reason === null || $entry->corrected_at === null ? null
            : new TimeEntryCorrection($entry->correction_reason, $entry->corrected_at, $corrector === null ? null : Reference::of($corrector), $correctorKey);

        return new TimeEntryResource(
            $session->publicId(),
            Reference::of($person),
            $session->starts_at,
            $session->ends_at,
            $entry?->started_at,
            $entry?->stopped_at,
            $correction,
        );
    }
}
