<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Programs;

use App\Contracts\People\PersonRepository;
use App\Contracts\Sessions\CategoryRepository;
use App\Http\Requests\Programs\ListProgramsRequest;
use App\Http\Resources\Programs\ProgramList;
use App\Services\Programs\ProgramListVisibility;
use App\Services\Programs\ProgramResources;
use App\Services\Programs\Programs;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the programs (docs/design.md EVT-1, EVT-17, ADM-1): the programs not retired, by name or by when their
 * last session started, as asked, each with its prices and seats, a line for every age band as the bands are
 * set now, its last session and its next session and what it is to the caller. The order is taken from anyone,
 * since every reader is given both sessions. A retired program is listed no more, and is read by its id. A caller who holds the permission for
 * every program lists them all; anyone else lists the programs they can come to, as the permission function
 * answers once for each audience, and the filter is in the query, so a page is whole whatever it leaves out.
 * A search keeps to the programs whose name holds every word, taken from anyone.
 * The filters on demand, whether a program needs a teacher and whether it has unmet demand, are taken
 * only from a caller who reads the demand for every program (EVT-18, REP-10), and from anyone else are
 * refused as a missing permission is, and counted as one (SEC-28). The filter on whether a program needs
 * more instructors is taken from anyone (EVT-41). The filter on whose list of instructors a program has a
 * person on takes the caller's own person from anyone, and another person only from a caller who sees the
 * instructors of every program, refused and counted so before anything is read (CERT-11, SEC-10); an id
 * that names nobody lists nothing. The filter on a category it names is taken from anyone, and an id that
 * names no category lists nothing (EVT-29). The filter on its type, Class or Event, is taken from anyone (EVT-1).
 *
 * Anyone may read it, a visitor too (POR-8). A caller nobody signed in is listed every program not retired,
 * whatever its audience, with nothing that concerns a program's instructors, and every filter keeps the
 * programs for members as it keeps the rest.
 */
final readonly class ListPrograms
{
    /**
     * @param  Programs  $programs  The programs.
     * @param  ProgramResources  $resources  The answer for each.
     * @param  ProgramListVisibility  $visibility  Which filters the caller may use, and which programs the list shows them.
     * @param  PersonRepository  $people  The person a list is filtered by.
     * @param  CategoryRepository  $categories  The category a list is filtered by.
     */
    public function __construct(
        private Programs $programs,
        private ProgramResources $resources,
        private ProgramListVisibility $visibility,
        private PersonRepository $people,
        private CategoryRepository $categories,
    ) {}

    /**
     * One page of the programs.
     *
     * @param  ListProgramsRequest  $request  The search, the filters and the page.
     * @return ProgramList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give;
     *                             `permissionMissing` for a filter on demand from a caller who does not read
     *                             the demand for every program, or for a person other than the caller's own
     *                             from one who does not see the instructors of every program; or
     *                             `secondFactorNeeded` where only their roles would let them and those powers
     *                             are not live.
     */
    public function __invoke(ListProgramsRequest $request): ProgramList|Refusal
    {
        $caller = Caller::of($request);
        $needsTeacher = $request->needsTeacher();
        $unmetDemand = $request->unmetDemand();
        $hasDemand = $request->hasDemand();
        $instructorId = $request->instructorId();
        $refused = $this->visibility->refusedFilter($caller, $needsTeacher !== null || $unmetDemand !== null || $hasDemand !== null, $instructorId);
        if ($refused !== null) {
            return $refused;
        }
        $instructor = $instructorId === null ? null : $this->people->find($instructorId);
        $categoryId = $request->categoryId();
        $category = $categoryId === null ? null : $this->categories->find($categoryId);
        if (($instructorId !== null && $instructor === null) || ($categoryId !== null && $category === null)) {
            $none = Page::empty($request->page());

            return new ProgramList([], null, null, $none->totalSize, $none->totalSizeIsMore);
        }
        $page = $this->programs->page($request->page(), $this->visibility->listedAudiences($caller), $request->scheduled(), $needsTeacher, $unmetDemand, $request->needsMoreInstructors(), $instructor?->id, $request->words(), $request->sort(), $request->retired(), $category?->key, $request->type(), $hasDemand);
        if ($page instanceof Refusal) {
            return $page;
        }

        return new ProgramList($this->resources->programs($page->items, $caller), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
