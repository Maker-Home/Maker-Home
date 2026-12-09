<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\InstructorPay;

use App\ApiClient\ApiPool;
use App\ApiClient\InstructorEarningList;
use App\ApiClient\InstructorEarningStatus;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\ApiClient\ReimbursementRequestList;
use App\ApiClient\ReimbursementRequestState;
use App\Http\Controllers\Admin\Events\ClassChoices;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;

/**
 * The Waiting tab of instructor pay as its list declares itself (docs/design.md ADM-1, INS-4, INS-5,
 * listInstructorEarnings): the instructor and the class, each shown from the start. The tab is the lines
 * that wait for approval, so the status is always waiting and has no pill. It has no search, no orders, no
 * built-in views, no report and no stepping, since the operation takes none of them. It asks the API for a
 * page of the lines with the query as the list's reader kept it.
 */
final readonly class WaitingList
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.instructorPay.index';

    /** The operation that answers the list. */
    public const string OPERATION = 'listInstructorEarnings';

    /** The address's field of the instructor. */
    public const string INSTRUCTOR = 'personId';

    /** The address's field of the class. */
    public const string CLASS_FIELD = 'eventId';

    /** The most reimbursement requests that wait the tab shows. */
    public const int REQUESTS = 50;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     */
    public function __construct(
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration, which AdminInstructorPayServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            filters: [
                ListFilter::person(self::INSTRUCTOR, 'Instructor')->shownFromStart(),
                ListFilter::record(self::CLASS_FIELD, 'Class', ClassChoices::class)->shownFromStart(),
            ],
        );
    }

    /**
     * The reimbursement requests that wait and name a class, under the tab's filters, asked in the page's first
     * round: the tab's second card, each the one request the page Reimbursements shows too (PAY-78).
     *
     * @param  ListQuery  $query  The list's query.
     * @return PendingCall<ReimbursementRequestList>
     */
    public function requests(ListQuery $query): PendingCall
    {
        return $this->pool->listReimbursementRequests(
            personId: $query->get(self::INSTRUCTOR),
            eventId: $query->get(self::CLASS_FIELD),
            onClass: true,
            state: ReimbursementRequestState::Waiting->value,
            limit: self::REQUESTS,
            returnTotalSize: true,
        );
    }

    /**
     * A page of the lines that wait.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): InstructorEarningList|Refusal
    {
        return $this->pool->listInstructorEarnings(
            personId: $query->get(self::INSTRUCTOR),
            eventId: $query->get(self::CLASS_FIELD),
            status: InstructorEarningStatus::Waiting,
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        )->answer();
    }
}
