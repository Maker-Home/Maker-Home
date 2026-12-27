<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Sessions;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Sessions\SchedulableProgram;
use App\Models\People\Person;
use App\Services\Sessions\SessionScheduling;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Refusal;
use App\Support\Sessions\ProgramDetails;

/**
 * List the programs a person may schedule a session of (EVT-11, POR-12): those whose list of instructors
 * names them, not retired, by name, each with its id, its name and its length where it states one. The
 * member's page to schedule a session calls it when it opens. A person on no program's list is given none.
 * A person lists their own alone: another person's id is answered as an id that names nobody (SEC-10). Held
 * whole and paged by the shared pager.
 */
final readonly class ListPersonSchedulablePrograms
{
    /**
     * @param  SessionScheduling  $scheduling  The programs.
     * @param  CursorPager  $pager  Pages the list.
     */
    public function __construct(
        private SessionScheduling $scheduling,
        private CursorPager $pager,
    ) {}

    /**
     * One page of the programs.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Person  $personId  The person the path named, the caller.
     * @return Page<SchedulableProgram>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Person $personId): Page|Refusal
    {
        $sliced = $this->pager->slice($this->scheduling->programsOf($personId), $request->page(), static fn (ProgramDetails $program): string => $program->id, boundTo: 'schedulablePrograms:'.$personId->public_id);
        if ($sliced instanceof Refusal) {
            return $sliced;
        }

        return $sliced->withItems(array_map(SchedulableProgram::of(...), $sliced->items));
    }
}
