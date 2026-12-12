<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Courses;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Courses\CourseInstructor;
use App\Models\Courses\Course;
use App\Models\People\Person;
use App\Services\Courses\CourseInstructors;
use App\Services\Permissions\PersonMentions;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Courses\CourseForAudience;
use App\Support\Refusal;

/**
 * List a course's instructors (docs/design.md CERT-11): the people who hold the certification the course
 * names for its teachers, current or due for renewal, by name, a page at a time, each with whether they
 * are active for the course, read for the page in one statement. One whose holding has
 * expired, lapsed or been revoked is on it no more. The Instructors card of the course's admin page reads
 * it. Each teacher is named to every caller who reads the list. Its permission is given by a role alone: a
 * person who reads the course only as one of the people who can come to it (EVT-17) is refused the list.
 */
final readonly class ListCourseInstructors
{
    /**
     * @param  CourseInstructors  $instructors  The list.
     * @param  PersonMentions  $mentions  Whose mentions the caller is given.
     */
    public function __construct(
        private CourseInstructors $instructors,
        private PersonMentions $mentions,
    ) {}

    /**
     * One page of them.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Course|CourseForAudience  $courseId  The course the path names.
     * @return Page<CourseInstructor>|Refusal A refusal: `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Course|CourseForAudience $courseId): Page|Refusal
    {
        $caller = Caller::of($request);
        $course = CourseForAudience::courseOf($courseId);
        $page = $this->instructors->page($course, $request->page(), fn (array $people): array => $this->mentions->givenAmong($people, $caller));
        if ($page instanceof Refusal) {
            return $page;
        }
        $active = $this->instructors->activeOf($course, $page->items);

        return $page->withItems(array_map(static fn (Person $person): CourseInstructor => CourseInstructor::of($person, in_array($person->id, $active, true)), $page->items));
    }
}
