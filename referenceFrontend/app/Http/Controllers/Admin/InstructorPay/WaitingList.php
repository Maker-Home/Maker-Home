<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\InstructorPay;

use App\ApiClient\ApiPool;
use App\ApiClient\InstructorEarningList;
use App\ApiClient\InstructorEarningStatus;
use App\ApiClient\Refusal;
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
