<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Courses;

use App\Contracts\People\PersonRecords;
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
use App\Support\Api\Page;
use App\Support\Courses\CoursesFor;
use App\Support\Refusal;

/**
 * List the courses (docs/design.md EVT-1, EVT-17, ADM-1): the courses not retired, by name or by when their
 * last class started, as asked, each with its prices and seats, a line for every age band as the bands are
 * set now, its last class and its next class and what it is to the caller. The order is taken from anyone,
 * since every reader is given both classes. A retired course is listed no more, and is read by its id. A caller who holds the permission for
 * every course lists them all; anyone else lists the courses they can come to, as the permission function
 * answers once for each audience, and the filter is in the query, so a page is whole whatever it leaves out.
 * A search keeps to the courses whose name holds every word, taken from anyone.
 * The filters on demand, whether a course needs a teacher and whether it is meeting demand, are taken
 * only from a caller who reads the demand for every course (EVT-18, REP-10), and from anyone else are
 * refused as a missing permission is, and counted as one (SEC-28). The filter on whether a course needs
 * more instructors is taken from anyone (EVT-41). The filter on whose list of instructors a course has a
 * person on takes the caller's own person from anyone, and another person only from a caller who sees the
 * instructors of every course, refused and counted so before anything is read (CERT-11, SEC-10); an id
 * that names nobody lists nothing.
 */
final readonly class ListCourses
{
    /**
     * @param  Courses  $courses  The courses.
     * @param  CourseAnswers  $answers  The answer for each.
     * @param  PermissionAnswer  $permissions  Which courses the caller reaches, and whether they read the demand for every one.
     * @param  RefusedPermissions  $refusals  Counts a refused filter as a security event.
     * @param  AfterTransactions  $after  Waits for the operation's transaction to end.
     * @param  PersonRecords  $people  The person a list is filtered by.
     */
    public function __construct(
        private Courses $courses,
        private CourseAnswers $answers,
        private PermissionAnswer $permissions,
        private RefusedPermissions $refusals,
        private AfterTransactions $after,
        private PersonRecords $people,
    ) {}

    /**
     * One page of the courses.
     *
     * @param  ListCoursesRequest  $request  The search, the filters and the page.
     * @return CourseList|Refusal A refusal with code `malformed` for a cursor this list did not give;
     *                            `permissionMissing` for a filter on demand from a caller who does not read
     *                            the demand for every course, or for a person other than the caller's own
     *                            from one who does not see the instructors of every course; or
     *                            `secondFactorNeeded` where only their roles would let them and those powers
     *                            are not live.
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
        $instructorId = $request->instructorId();
        if ($instructorId !== null && $instructorId !== $caller->personId?->value) {
            $instructors = $this->permissions->holdsForEveryRecord($caller, Permission::EventsCourseInstructorView);
            if ($instructors !== true) {
                $this->after->run(function () use ($caller): void {
                    $this->refusals->refusedPermission($caller->logName());
                });

                return $instructors;
            }
        }
        $instructor = $instructorId === null ? null : $this->people->find($instructorId);
        if ($instructorId !== null && $instructor === null) {
            $none = Page::empty($request->page());

            return new CourseList([], null, null, $none->totalSize, $none->totalSizeIsMore);
        }
        $page = $this->courses->page($request->page(), $this->audiencesOf($caller), $request->scheduled(), $needsTeacher, $notMeetingDemand, $request->needsMoreInstructors(), $instructor?->id, $request->words(), $request->sort());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new CourseList($this->answers->courses($page->items, $caller), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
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

        return array_values(array_filter(EventAudience::cases(), fn (EventAudience $audience): bool => $this->permissions->forRecord($caller, [Permission::EventsCourseView, Permission::EventsCourseMineView], new CoursesFor($audience)) === true));
    }
}
