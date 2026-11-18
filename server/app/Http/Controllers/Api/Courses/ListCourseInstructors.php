<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Courses;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\Courses\Course;
use App\Models\People\Person;
use App\Services\Courses\CourseInstructors;
use App\Services\People\PersonViews;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Courses\CourseForAudience;
use App\Support\Refusal;

/**
 * List a course's instructors (docs/design.md CERT-11): the people who hold the certification the course
 * names for its teachers, current or due for renewal, by name, a page at a time. One whose holding has
 * expired, lapsed or been revoked is on it no more. The Instructors card of the course's admin page reads
 * it. A person whose name the caller may not see is on no page, and is left out before the page is cut,
 * so neither a count nor an empty page tells of them (R129). Its permission is given by a role alone: a
 * person who reads the course only as one of the people who can come to it (EVT-17) is refused the list.
 */
final readonly class ListCourseInstructors
{
    /**
     * @param  CourseInstructors  $instructors  The list.
     * @param  PersonViews  $views  Whose names the caller may see.
     */
    public function __construct(
        private CourseInstructors $instructors,
        private PersonViews $views,
    ) {}

    /**
     * One page of them.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Course|CourseForAudience  $courseId  The course the path names.
     * @return Page<PersonSummary>|Refusal A refusal: `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Course|CourseForAudience $courseId): Page|Refusal
    {
        $caller = Caller::of($request);
        $page = $this->instructors->page(CourseForAudience::courseOf($courseId), $request->page(), fn (array $people): array => $this->views->nameable($people, $caller));
        if ($page instanceof Refusal) {
            return $page;
        }

        return new Page(array_map(static fn (Person $person): PersonSummary => PersonSummary::of($person), $page->items), $page->nextCursor);
    }
}
