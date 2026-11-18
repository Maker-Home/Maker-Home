<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\TimeEntries;

use App\Contracts\EventGround\TimedClasses;
use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\RecordReach;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Relationship;
use App\Http\Requests\TimeEntries\ListEventTimeEntriesRequest;
use App\Http\Resources\TimeEntries\TimeEntryList;
use App\Models\Events\Event;
use App\Services\TimeEntries\TimeEntryAnswers;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List when each instructor of a class was to start and end each meeting and when they really started and
 * stopped it (docs/design.md INS-1, INS-2): an entry for each instructor at each meeting, in the meetings'
 * order and then by name, whether or not a time is recorded, and the recorded entry of a person since taken
 * off the class. The teacher card and the admin's page of a class's attendance read it. An instructor who
 * reaches the class only through teaching it is answered their own entries and no other instructor's,
 * since with the class's rate another's times are their pay (INS-7); a caller who holds the permission for
 * every class, by a role, is answered every instructor's, an instructor of the class or not. A meeting of
 * another event lists nothing, and so does a class that is not timed: a time recorded for one while it was
 * stays stored, and is shown nowhere.
 */
final readonly class ListEventTimeEntries
{
    /**
     * @param  TimeEntryAnswers  $answers  The entries.
     * @param  TimedClasses  $timed  Whether the class is timed.
     * @param  RecordReach  $reach  Whether the caller reaches the class through teaching it.
     * @param  PermissionAnswer  $permissions  Whether the caller reads every class's times by a role.
     */
    public function __construct(
        private TimeEntryAnswers $answers,
        private TimedClasses $timed,
        private RecordReach $reach,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * One page of the entries.
     *
     * @param  ListEventTimeEntriesRequest  $request  The meeting and the page.
     * @param  Event  $eventId  The class the path names.
     * @return TimeEntryList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListEventTimeEntriesRequest $request, Event $eventId): TimeEntryList|Refusal
    {
        if (! $this->timed->isTimed($eventId)) {
            return new TimeEntryList([], null);
        }
        $meetingId = $request->meetingId();
        $meeting = $meetingId === null ? null : $this->answers->meetingOf($eventId, $meetingId);
        if ($meetingId !== null && $meeting === null) {
            return new TimeEntryList([], null);
        }
        $page = $this->answers->page($eventId, $meeting, $request->page(), $this->onlyOf(Caller::of($request), $eventId));
        if ($page instanceof Refusal) {
            return $page;
        }

        return new TimeEntryList($page->items, $page->nextCursor);
    }

    /**
     * The public id of the one person whose entries the caller is answered: their own, where they reach the
     * class only through the relationship `instructor`; null for every instructor's, where they hold the
     * permission for every class by a role, or reach this class by a role alone.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Event  $event  The class.
     */
    private function onlyOf(Caller $caller, Event $event): ?string
    {
        if (! in_array(Relationship::Instructor, $this->reach->reachedThrough($caller, Permission::EventsTimeEntryView, $event), true)) {
            return null;
        }
        if ($this->permissions->holdsForEveryRecord($caller, Permission::EventsTimeEntryView) === true) {
            return null;
        }

        // A caller reached through the relationship always names a person; one that did not would match none.
        return $caller->personId->value ?? '';
    }
}
