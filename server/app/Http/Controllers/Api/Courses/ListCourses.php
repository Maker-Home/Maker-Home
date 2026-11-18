<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Courses;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Events\EventAudience;
use App\Http\Requests\Courses\ListCoursesRequest;
use App\Http\Resources\Courses\CourseList;
use App\Services\Courses\CourseAnswers;
use App\Services\Courses\Courses;
use App\Support\Api\Caller;
use App\Support\Courses\CoursesFor;
use App\Support\Refusal;

/**
 * List the courses (docs/design.md EVT-1, EVT-17): the courses not retired, by name, each with its prices
 * and seats, a line for every age band as the bands are set now, its next class and what it is to the
 * caller. A retired course is listed no more, and is read by its id. A caller who holds the permission for
 * every course lists them all; anyone else lists the courses they can come to, as the permission function
 * answers once for each audience, and the filter is in the query, so a page is whole whatever it leaves out.
 */
final readonly class ListCourses
{
    /**
     * @param  Courses  $courses  The courses.
     * @param  CourseAnswers  $answers  The answer for each.
     * @param  PermissionAnswer  $permissions  Which courses the caller reaches.
     */
    public function __construct(
        private Courses $courses,
        private CourseAnswers $answers,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * One page of the courses.
     *
     * @param  ListCoursesRequest  $request  The filter and the page.
     * @return CourseList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListCoursesRequest $request): CourseList|Refusal
    {
        $caller = Caller::of($request);
        $page = $this->courses->page($request->page(), $this->audiencesOf($caller), $request->scheduled());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new CourseList($this->answers->courses($page->items, $caller), $page->nextCursor);
    }

    /**
     * The audiences whose courses the caller reaches: null for every one, to a caller who holds the
     * permission for every course; otherwise those the permission function answers the caller is in.
     *
     * @param  Caller  $caller  Who is calling.
     * @return ?list<EventAudience>
     */
    private function audiencesOf(Caller $caller): ?array
    {
        if ($this->permissions->holdsForEveryRecord($caller, Permission::EventsCourseView) === true) {
            return null;
        }

        return array_values(array_filter(EventAudience::cases(), fn (EventAudience $audience): bool => $this->permissions->forRecord($caller, Permission::EventsCourseView, new CoursesFor($audience)) === true));
    }
}
