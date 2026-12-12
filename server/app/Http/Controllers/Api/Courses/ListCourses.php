<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Courses;

use App\Contracts\Events\EventCategoryRepository;
use App\Contracts\People\PersonRepository;
use App\Http\Requests\Courses\ListCoursesRequest;
use App\Http\Resources\Courses\CourseList;
use App\Services\Courses\CourseListVisibility;
use App\Services\Courses\CourseResources;
use App\Services\Courses\Courses;
use App\Support\Api\Caller;
use App\Support\Api\Page;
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
 * that names nobody lists nothing. The filter on a category it names is taken from anyone, and an id that
 * names no category lists nothing (EVT-29).
 *
 * Anyone may read it, a visitor too (POR-8). A caller nobody signed in is listed the courses for everyone
 * whole, with nothing that concerns a course's instructors, and the courses for members in the short
 * form, its id, name, categories, who can come and picture alone, as the calendar lists an event for
 * members (EVT-2); a filter on what the short form does not give, whether a class is coming or whether it
 * needs more instructors, leaves those out for that caller.
 */
final readonly class ListCourses
{
    /**
     * @param  Courses  $courses  The courses.
     * @param  CourseResources  $resources  The answer for each.
     * @param  CourseListVisibility  $visibility  Which filters the caller may use, and which courses the list shows them.
     * @param  PersonRepository  $people  The person a list is filtered by.
     * @param  EventCategoryRepository  $categories  The category a list is filtered by.
     */
    public function __construct(
        private Courses $courses,
        private CourseResources $resources,
        private CourseListVisibility $visibility,
        private PersonRepository $people,
        private EventCategoryRepository $categories,
    ) {}

    /**
     * One page of the courses.
     *
     * @param  ListCoursesRequest  $request  The search, the filters and the page.
     * @return CourseList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give;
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
        $instructorId = $request->instructorId();
        $refused = $this->visibility->refusedFilter($caller, $needsTeacher !== null || $notMeetingDemand !== null, $instructorId);
        if ($refused !== null) {
            return $refused;
        }
        $instructor = $instructorId === null ? null : $this->people->find($instructorId);
        $categoryId = $request->categoryId();
        $category = $categoryId === null ? null : $this->categories->find($categoryId);
        if (($instructorId !== null && $instructor === null) || ($categoryId !== null && $category === null)) {
            $none = Page::empty($request->page());

            return new CourseList([], null, null, $none->totalSize, $none->totalSizeIsMore);
        }
        $audiences = $this->visibility->visitorsAudiences($caller, $this->visibility->audiencesOf($caller));
        // A filter on what the short form does not give leaves the courses answered short out (R402).
        $short = $request->scheduled() === null && $request->needsMoreInstructors() === null ? $audiences['short'] : [];
        $listed = $audiences['whole'] === null ? null : [...$audiences['whole'], ...$short];
        $page = $this->courses->page($request->page(), $listed, $request->scheduled(), $needsTeacher, $notMeetingDemand, $request->needsMoreInstructors(), $instructor?->id, $request->words(), $request->sort(), $request->retired(), $category?->key);
        if ($page instanceof Refusal) {
            return $page;
        }

        return new CourseList($this->resources->courses($page->items, $caller, $short), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
