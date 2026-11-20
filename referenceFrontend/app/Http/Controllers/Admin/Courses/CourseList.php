<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Courses;

use App\ApiClient\ApiClient;
use App\ApiClient\CourseList as Courses;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;

/**
 * The list of courses as it declares itself (docs/design.md ADM-1, EVT-1, listCourses): the search by
 * name; whether a course has a class coming and whether it needs a teacher, shown from the start; whether
 * it is not meeting demand and whether it needs more instructors, under Add filter; each yes or no. The
 * two of demand are shown with the permission the contract names for their fields. It has no orders, since
 * the operation takes no `sort`, no built-in views, no report and no stepping. It asks the API for a page
 * of the list with the query as the list's reader kept it.
 */
final readonly class CourseList
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.courses.index';

    /**
     * @param  ApiClient  $api  The API.
     */
    public function __construct(
        private ApiClient $api,
    ) {}

    /**
     * The list's declaration, which CoursesAdminServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        $demand = PermissionKey::EventsDemandView;

        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: 'listCourses',
            search: ListFilter::text('search', 'Name'),
            filters: [
                ListFilter::yesOrNo('scheduled', 'Scheduled')->shownFromStart(),
                ListFilter::yesOrNo('needsTeacher', 'Needs a teacher', $demand)->shownFromStart(),
                ListFilter::yesOrNo('notMeetingDemand', 'Not meeting demand', $demand),
                ListFilter::yesOrNo('needsMoreInstructors', 'Needs more instructors'),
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
        return $this->api->listCourses(
            search: $query->get('search'),
            scheduled: $query->bool('scheduled'),
            needsTeacher: $query->bool('needsTeacher'),
            notMeetingDemand: $query->bool('notMeetingDemand'),
            needsMoreInstructors: $query->bool('needsMoreInstructors'),
            cursor: $query->get(ListDeclaration::CURSOR),
        );
    }
}
