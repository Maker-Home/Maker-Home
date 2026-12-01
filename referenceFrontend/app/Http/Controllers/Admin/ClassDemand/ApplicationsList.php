<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ClassDemand;

use App\ApiClient\ApiPool;
use App\ApiClient\InstructorApplicationList;
use App\ApiClient\InstructorApplicationStatus;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Events\CourseChoices;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;

/**
 * The Applications tab of Class demand as its list declares itself (docs/design.md ADM-1, EVT-41,
 * listInstructorApplications): the course and the status, each shown from the start, and the built-in view
 * Open, which the tab opens. It has no search, no orders, no report and no stepping, since the operation
 * takes none of them. It asks the API for a page of the applications with the query as the list's reader
 * kept it.
 */
final readonly class ApplicationsList
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.classDemand.applications';

    /** The operation that answers the list. */
    public const string OPERATION = 'listInstructorApplications';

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
                ListFilter::record(ClassDemandTabs::COURSE, 'Course', CourseChoices::class)->shownFromStart(),
                ListFilter::choice(ClassDemandTabs::STATUS, 'Status', ClassDemandTabs::statuses(InstructorApplicationStatus::cases()))->shownFromStart(),
            ],
            views: [ClassDemandTabs::openView()],
        );
    }

    /**
     * A page of the applications.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): InstructorApplicationList|Refusal
    {
        return $this->pool->listInstructorApplications(
            courseId: $query->get(ClassDemandTabs::COURSE),
            status: InstructorApplicationStatus::tryFrom($query->get(ClassDemandTabs::STATUS) ?? ''),
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        )->answer();
    }
}
