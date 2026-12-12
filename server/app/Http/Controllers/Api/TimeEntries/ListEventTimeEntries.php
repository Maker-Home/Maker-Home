<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\TimeEntries;

use App\Contracts\Events\TimedClasses;
use App\Http\Requests\TimeEntries\ListEventTimeEntriesRequest;
use App\Http\Resources\TimeEntries\TimeEntryList;
use App\Models\Events\Event;
use App\Services\TimeEntries\TimeEntryResources;
use App\Support\Api\Caller;
use App\Support\Api\Page;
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
     * @param  TimeEntryResources  $resources  The entries, and whose the caller is given.
     * @param  TimedClasses  $timed  Whether the class is timed.
     */
    public function __construct(
        private TimeEntryResources $resources,
        private TimedClasses $timed,
    ) {}

    /**
     * One page of the entries.
     *
     * @param  ListEventTimeEntriesRequest  $request  The meeting and the page.
     * @param  Event  $eventId  The class the path names.
     * @return TimeEntryList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListEventTimeEntriesRequest $request, Event $eventId): TimeEntryList|Refusal
    {
        if (! $this->timed->isTimed($eventId)) {
            $none = Page::empty($request->page());

            return new TimeEntryList([], null, null, $none->totalSize, $none->totalSizeIsMore);
        }
        $meetingId = $request->meetingId();
        $meeting = $meetingId === null ? null : $this->resources->meetingOf($eventId, $meetingId);
        if ($meetingId !== null && $meeting === null) {
            $none = Page::empty($request->page());

            return new TimeEntryList([], null, null, $none->totalSize, $none->totalSizeIsMore);
        }
        $page = $this->resources->page($eventId, $meeting, $request->page(), $this->resources->onlyPersonOf(Caller::of($request), $eventId));
        if ($page instanceof Refusal) {
            return $page;
        }

        return new TimeEntryList($page->items, $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
