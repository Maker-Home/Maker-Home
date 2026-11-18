<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Courses;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Courses\CourseList;
use App\Services\Courses\CourseAnswers;
use App\Services\Courses\Courses;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List the courses (docs/design.md EVT-1): the courses not retired, by name, each with its prices and
 * seats and a line for every age band as the bands are set now. A retired course is listed no more, and is read by
 * its id.
 */
final readonly class ListCourses
{
    /**
     * @param  Courses  $courses  The courses.
     * @param  CourseAnswers  $answers  The answer for each.
     */
    public function __construct(
        private Courses $courses,
        private CourseAnswers $answers,
    ) {}

    /**
     * One page of the courses.
     *
     * @param  PagedListRequest  $request  The page.
     * @return CourseList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): CourseList|Refusal
    {
        $page = $this->courses->page($request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new CourseList($this->answers->courses($page->items, Caller::of($request)), $page->nextCursor);
    }
}
