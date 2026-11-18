<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Courses;

use App\Contracts\PermissionAnswer;
use App\Contracts\RateLimits\RefusedPermissions;
use App\Enums\Catalogue\Permission;
use App\Enums\Events\EventAudience;
use App\Http\Requests\Courses\ListCoursesRequest;
use App\Http\Resources\Courses\CourseList;
use App\Services\Courses\CourseAnswers;
use App\Services\Courses\Courses;
use App\Services\RateLimits\AfterTransactions;
use App\Support\Api\Caller;
use App\Support\Courses\CoursesFor;
use App\Support\Refusal;

/**
 * List the courses (docs/design.md EVT-1, EVT-17): the courses not retired, by name, each with its prices
 * and seats, a line for every age band as the bands are set now, its next class and what it is to the
 * caller. A retired course is listed no more, and is read by its id. A caller who holds the permission for
 * every course lists them all; anyone else lists the courses they can come to, as the permission function
 * answers once for each audience, and the filter is in the query, so a page is whole whatever it leaves out.
 * The filters on demand, whether a course needs a teacher and whether it is meeting demand, are taken
 * only from a caller who reads the demand for every course (EVT-18, REP-10), and from anyone else are
 * refused as a missing permission is, and counted as one (SEC-28).
 */
final readonly class ListCourses
{
    /**
     * @param  Courses  $courses  The courses.
     * @param  CourseAnswers  $answers  The answer for each.
     * @param  PermissionAnswer  $permissions  Which courses the caller reaches, and whether they read the demand for every one.
     * @param  RefusedPermissions  $refusals  Counts a refused filter as a security event.
     * @param  AfterTransactions  $after  Waits for the operation's transaction to end.
     */
    public function __construct(
        private Courses $courses,
        private CourseAnswers $answers,
        private PermissionAnswer $permissions,
        private RefusedPermissions $refusals,
        private AfterTransactions $after,
    ) {}

    /**
     * One page of the courses.
     *
     * @param  ListCoursesRequest  $request  The filter and the page.
     * @return CourseList|Refusal A refusal with code `malformed` for a cursor this list did not give;
     *                            `permissionMissing` for a filter on demand from a caller who does not read
     *                            the demand for every course, or `secondFactorNeeded` where only their
     *                            roles would let them and those powers are not live.
     */
    public function __invoke(ListCoursesRequest $request): CourseList|Refusal
    {
        $caller = Caller::of($request);
        $needsTeacher = $request->needsTeacher();
        $notMeetingDemand = $request->notMeetingDemand();
        if ($needsTeacher !== null || $notMeetingDemand !== null) {
            $demand = $this->permissions->holdsForEveryRecord($caller, Permission::EventsDemandView);
            if ($demand !== true) {
                $this->after->run(function () use ($caller): void {
                    $this->refusals->refusedPermission($caller->logName());
                });

                return $demand;
            }
        }
        $page = $this->courses->page($request->page(), $this->audiencesOf($caller), $request->scheduled(), $needsTeacher, $notMeetingDemand);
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
