<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Events;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Calendar\CalendarEventList;
use App\Models\Courses\Course;
use App\Services\Events\CourseEventsInclude;
use App\Support\Api\Caller;
use App\Support\Courses\CourseForAudience;
use App\Support\Refusal;

/**
 * List a course's coming classes (docs/design.md EVT-1, API-25): its events from today on, in every state, the
 * soonest first, each answered as the calendar answers it to a caller who reads every event. The read of the
 * course gives its first page as an include, and this list goes on from that page's cursor. Its pages are read as
 * the include reads its first ({@see CourseEventsInclude::page()}).
 */
final readonly class ListCourseEvents
{
    /**
     * @param  CourseEventsInclude  $events  The pages of the course's coming classes.
     */
    public function __construct(private CourseEventsInclude $events) {}

    /**
     * One page of the course's coming classes.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Course|CourseForAudience  $courseId  The course the path names.
     * @return CalendarEventList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Course|CourseForAudience $courseId): CalendarEventList|Refusal
    {
        return $this->events->page(CourseForAudience::courseOf($courseId), $request->page(), Caller::of($request), stamped: true);
    }
}
