<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ClassDemand;

use App\ApiClient\ApiPool;
use App\ApiClient\CourseList;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;

/**
 * The Demand tab of Class demand as its list declares itself (docs/design.md ADM-1, EVT-20, listCourses):
 * whether a course needs a teacher and whether it is not meeting its demand, each yes or no, shown from the
 * start, each shown with the permission the contract names for its field. A needs-attention list's links
 * set one of them. It has no search, no orders, no built-in views, no report and no stepping. It asks the
 * API for a page of the courses with the query as the list's reader kept it.
 */
final readonly class ClassDemandList
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.classDemand.index';

    /** The operation that answers the list. */
    public const string OPERATION = 'listCourses';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     */
    public function __construct(
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration, which ClassDemandAdminServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            filters: [
                ListFilter::yesOrNo('needsTeacher', ClassDemandWords::NEEDS_TEACHER, PermissionKey::EventsDemandView)->shownFromStart(),
                ListFilter::yesOrNo('notMeetingDemand', ClassDemandWords::NOT_MEETING_DEMAND, PermissionKey::EventsDemandView)->shownFromStart(),
            ],
        );
    }

    /**
     * A page of the courses.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): CourseList|Refusal
    {
        return $this->pool->listCourses(
            needsTeacher: $query->bool('needsTeacher'),
            notMeetingDemand: $query->bool('notMeetingDemand'),
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        )->answer();
    }
}
