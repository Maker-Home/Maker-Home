<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\TimeEntries;

use App\Http\Requests\TimeEntries\ListSessionTimeEntriesRequest;
use App\Http\Resources\TimeEntries\TimeEntryList;
use App\Models\Sessions\Session;
use App\Services\TimeEntries\SessionTimeEntriesInclude;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List when each instructor of a session was to start and end it and when they really started and stopped it
 * (docs/design.md INS-1, INS-2): an entry for each instructor, by name, whether or not a time is recorded, and the recorded entry of a person since taken
 * off the session. The teacher card and the admin's page of a session's attendance read it. An instructor who
 * reaches the session only through teaching it is answered their own entries and no other instructor's,
 * since with the session's rate another's times are their pay (INS-7); a caller who holds the permission for
 * every session, by a role, is answered every instructor's, an instructor of the session or not. A session that
 * is not timed lists nothing: a time recorded for one while it was
 * stays stored, and is shown nowhere. The read of the session gives the first page as its include `timeEntries`.
 */
final readonly class ListSessionTimeEntries
{
    /**
     * @param  SessionTimeEntriesInclude  $entries  The page, as the read of the session's include builds it.
     */
    public function __construct(
        private SessionTimeEntriesInclude $entries,
    ) {}

    /**
     * One page of the entries.
     *
     * @param  ListSessionTimeEntriesRequest  $request  The page.
     * @param  Session  $sessionId  The class the path names.
     * @return TimeEntryList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListSessionTimeEntriesRequest $request, Session $sessionId): TimeEntryList|Refusal
    {
        return $this->entries->page($sessionId, $request->page(), Caller::of($request));
    }
}
