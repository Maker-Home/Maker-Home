<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Sessions;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Calendar\SessionList;
use App\Models\Programs\Program;
use App\Services\Sessions\ProgramSessionsInclude;
use App\Support\Api\Caller;
use App\Support\Programs\ProgramForAudience;
use App\Support\Refusal;

/**
 * List a program's coming sessions (docs/design.md EVT-1, API-25): its sessions from today on, in every state, the
 * soonest first, each answered as the calendar answers it to a caller who reads every session. The read of the
 * program gives its first page as an include, and this list goes on from that page's cursor. Its pages are read as
 * the include reads its first ({@see ProgramSessionsInclude::page()}).
 */
final readonly class ListProgramSessions
{
    /**
     * @param  ProgramSessionsInclude  $sessions  The pages of the program's coming sessions.
     */
    public function __construct(private ProgramSessionsInclude $sessions) {}

    /**
     * One page of the program's coming classes.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Program|ProgramForAudience  $programId  The program the path names.
     * @return SessionList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Program|ProgramForAudience $programId): SessionList|Refusal
    {
        return $this->sessions->page(ProgramForAudience::programOf($programId), $request->page(), Caller::of($request), stamped: true);
    }
}
