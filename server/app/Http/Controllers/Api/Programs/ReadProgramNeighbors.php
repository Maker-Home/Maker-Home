<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Programs;

use App\Contracts\People\PersonRepository;
use App\Contracts\Sessions\CategoryRepository;
use App\Http\Requests\Programs\ReadProgramNeighborsRequest;
use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Models\Programs\Program;
use App\Services\Programs\ProgramListVisibility;
use App\Services\Programs\Programs;
use App\Support\Api\Caller;
use App\Support\Api\Neighbors;
use App\Support\Programs\ProgramForAudience;
use App\Support\Refusal;

/**
 * Read where a program stands in the list of programs (docs/design.md ADM-1, R526): the programs before and
 * after it under the list's own search, filters and order, as listing the programs gives them to the
 * caller, its place and the total, so that a program's page can step through the list it was opened from.
 * Each neighbor is named by its name. The list is worked out afresh and nothing is kept. It is read as the
 * list is: a caller who holds the permission for every program steps through them all, anyone else through
 * the programs they can come to, and a filter the list refuses the caller is refused here the same way and
 * counted the same. A program the list no longer keeps keeps its place by its own values of the order; an
 * instructor's id that names nobody lists nothing.
 */
final readonly class ReadProgramNeighbors
{
    /**
     * @param  Programs  $programs  The list.
     * @param  ProgramListVisibility  $visibility  Which filters the caller may use, and which programs the list shows them.
     * @param  PersonRepository  $people  The person a list is filtered by.
     * @param  CategoryRepository  $categories  The category a list is filtered by.
     */
    public function __construct(
        private Programs $programs,
        private ProgramListVisibility $visibility,
        private PersonRepository $people,
        private CategoryRepository $categories,
    ) {}

    /**
     * The program's place.
     *
     * @param  ReadProgramNeighborsRequest  $request  The list's search, filters and order.
     * @param  Program|ProgramForAudience  $programId  The program the path named.
     * @return ListNeighbors|Refusal A refusal with code `permissionMissing` for a filter on demand from a
     *                               caller who does not read the demand for every program, or for a person
     *                               other than the caller's own from one who does not see the instructors
     *                               of every program; or `secondFactorNeeded` where only their roles would
     *                               let them and those powers are not live.
     */
    public function __invoke(ReadProgramNeighborsRequest $request, Program|ProgramForAudience $programId): ListNeighbors|Refusal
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
            return ListNeighbors::of(Neighbors::none());
        }
        $neighbors = $this->programs->neighbors(ProgramForAudience::programOf($programId), $this->visibility->audiencesOf($caller), $request->scheduled(), $needsTeacher, $unmetDemand,
            $request->needsMoreInstructors(), $instructor?->id, $request->words(), $request->sort(), $request->retired(), $category?->key, $request->type(), $hasDemand);

        return ListNeighbors::of($neighbors->map(static fn (Program $program): ListNeighbor => new ListNeighbor($program->publicId(), $program->name)));
    }
}
