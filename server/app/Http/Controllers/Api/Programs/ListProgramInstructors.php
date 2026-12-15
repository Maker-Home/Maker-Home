<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Programs;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Programs\ProgramInstructor;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Services\Permissions\PersonMentions;
use App\Services\Programs\ClassOnly;
use App\Services\Programs\ProgramInstructors;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Programs\ProgramForAudience;
use App\Support\Refusal;

/**
 * List a program's instructors (docs/design.md CERT-11): the people who hold the certification the program
 * names for its teachers, current or due for renewal, by name, a page at a time, each with whether they
 * are active for the program, read for the page in one statement. One whose holding has
 * expired, lapsed or been revoked is on it no more. The Instructors card of the program's admin page reads
 * it. Each teacher is named to every caller who reads the list. Its permission is given by a role alone: a
 * person who reads the program only as one of the people who can come to it (EVT-17) is refused the list.
 * A program of type event has no instructors, and is refused (EVT-1).
 */
final readonly class ListProgramInstructors
{
    /**
     * @param  ProgramInstructors  $instructors  The list.
     * @param  PersonMentions  $mentions  Whose mentions the caller is given.
     */
    public function __construct(
        private ProgramInstructors $instructors,
        private PersonMentions $mentions,
    ) {}

    /**
     * One page of them.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Program|ProgramForAudience  $programId  The program the path names.
     * @return Page<ProgramInstructor>|Refusal A refusal: `invalidArgument` for a cursor this list did not give, `notAClass` for a program of type event.
     */
    public function __invoke(PagedListRequest $request, Program|ProgramForAudience $programId): Page|Refusal
    {
        $caller = Caller::of($request);
        $program = ProgramForAudience::programOf($programId);
        $notAClass = ClassOnly::ofProgram($program);
        if ($notAClass !== null) {
            return $notAClass;
        }
        $page = $this->instructors->page($program, $request->page(), fn (array $people): array => $this->mentions->givenAmong($people, $caller));
        if ($page instanceof Refusal) {
            return $page;
        }
        $active = $this->instructors->activeOf($program, $page->items);

        return $page->withItems(array_map(static fn (Person $person): ProgramInstructor => ProgramInstructor::of($person, in_array($person->id, $active, true)), $page->items));
    }
}
