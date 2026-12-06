<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Courses;

use App\ApiClient\ApiPool;
use App\ApiClient\CourseList as Courses;
use App\ApiClient\CourseSort;
use App\ApiClient\ListNeighbors;
use App\ApiClient\PendingCall;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Support\Admin\Lists\BuiltInView;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListOrder;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\NeighborsRead;

/**
 * The list of courses as it declares itself (docs/design.md ADM-1, EVT-1, listCourses, readCourseNeighbors): the search by
 * name; whether a course has a class coming and whether it needs a teacher, shown from the start; whether
 * it is not meeting demand and whether it needs more instructors, each yes or no, and its instructor, a
 * person, under Add filter. The two of demand and the instructor are shown with the permission the
 * contract names for their fields; the API takes the caller's own person as the instructor from anyone,
 * and another person only from a caller who sees the instructors of every course. Its orders are by name
 * and by when each was last offered, each either way, which every reader may ask for; it has no built-in
 * views. A course's page opened from it steps through it. Its report, `courseList`, takes its
 * search, its filters and its order by the same names, so its Views menu holds the person's own saved views and those
 * others share; a saved view that holds a filter the person may not use
 * is refused by the API, and the page draws the refusal above the bar. It asks the API for a page of the
 * list, and for a course's neighbors in it, with the query as the list's reader kept it.
 */
final readonly class CourseList implements NeighborsRead
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.courses.index';

    /** The operation that answers the list. */
    public const string OPERATION = 'listCourses';

    /** The report of this list, which takes its search, its filters and its order by the same names. */
    public const string REPORT = 'courseList';

    /**
     * @param  ApiPool  $pool  The request's reads sent together, for the read of a record's neighbors.
     */
    public function __construct(
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration, which CoursesAdminServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        $demand = PermissionKey::EventsDemandView;

        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            neighbors: self::class,
            report: self::REPORT,
            search: ListFilter::text('search', 'Name'),
            filters: [
                ListFilter::yesOrNo('scheduled', 'Scheduled')->shownFromStart(),
                ListFilter::yesOrNo('needsTeacher', 'Needs a teacher', $demand)->shownFromStart(),
                ListFilter::yesOrNo('notMeetingDemand', 'Not meeting demand', $demand),
                ListFilter::yesOrNo('needsMoreInstructors', 'Needs more instructors'),
                ListFilter::person('instructorId', 'Instructor', 'listCourseInstructors'),
                ListFilter::retired(),
            ],
            views: [BuiltInView::retired()],
            orders: [
                new ListOrder(CourseSort::Name->value, 'Name, A to Z'),
                new ListOrder(CourseSort::MinusName->value, 'Name, Z to A'),
                new ListOrder(CourseSort::LastClass->value, 'Last offered, oldest first'),
                new ListOrder(CourseSort::MinusLastClass->value, 'Last offered, newest first'),
            ],
        );
    }

    /**
     * A page of the list.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): Courses|Refusal
    {
        return $this->pool->listCourses(
            search: $query->get('search'),
            scheduled: $query->bool('scheduled'),
            needsTeacher: $query->bool('needsTeacher'),
            notMeetingDemand: $query->bool('notMeetingDemand'),
            needsMoreInstructors: $query->bool('needsMoreInstructors'),
            instructorId: $query->get('instructorId'),
            retired: $query->bool(ListFilter::RETIRED),
            sort: CourseSort::tryFrom($query->get(ListDeclaration::SORT) ?? ''),
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        )->answer();
    }

    /**
     * Ask for a course's neighbors in the list, with the same search, filters and order, and no page.
     *
     * @param  string  $recordId  The course's id.
     * @param  ListQuery  $query  The list's query, as its reader kept it.
     * @return PendingCall<ListNeighbors>
     */
    #[\Override]
    public function askNeighbors(string $recordId, ListQuery $query): PendingCall
    {
        return $this->pool->readCourseNeighbors(
            $recordId,
            search: $query->get('search'),
            scheduled: $query->bool('scheduled'),
            needsTeacher: $query->bool('needsTeacher'),
            notMeetingDemand: $query->bool('notMeetingDemand'),
            needsMoreInstructors: $query->bool('needsMoreInstructors'),
            instructorId: $query->get('instructorId'),
            retired: $query->bool(ListFilter::RETIRED),
            sort: CourseSort::tryFrom($query->get(ListDeclaration::SORT) ?? ''),
        );
    }
}
