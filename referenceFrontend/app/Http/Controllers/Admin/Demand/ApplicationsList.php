<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Demand;

use App\ApiClient\ApiPool;
use App\ApiClient\InstructorApplicationList;
use App\ApiClient\InstructorApplicationStatus;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Sessions\ProgramChoices;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;

/**
 * The Applications tab of the Demand page as its list declares itself (docs/design.md ADM-1, EVT-41,
 * listInstructorApplications): the program and the status, each shown from the start, and the built-in view
 * Open, which the tab opens. It has no search, no orders, no report and no stepping, since the operation
 * takes none of them. It asks the API for a page of the applications with the query as the list's reader
 * kept it.
 */
final readonly class ApplicationsList
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.demand.applications';

    /** The operation that answers the list. */
    public const string OPERATION = 'listInstructorApplications';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     */
    public function __construct(
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration, which DemandAdminServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            filters: [
                ListFilter::record(DemandTabs::PROGRAM, 'Program', ProgramChoices::class)->shownFromStart(),
                ListFilter::choice(DemandTabs::STATUS, 'Status', DemandTabs::statuses(InstructorApplicationStatus::cases()))->shownFromStart(),
            ],
            views: [DemandTabs::openView()],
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
            programId: $query->get(DemandTabs::PROGRAM),
            status: InstructorApplicationStatus::tryFrom($query->get(DemandTabs::STATUS) ?? ''),
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        )->answer();
    }
}
