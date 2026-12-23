<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\InstructorPay;

use App\ApiClient\ApiPool;
use App\ApiClient\PersonPaymentList;
use App\ApiClient\Refusal;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;

/**
 * The Paid tab of instructor pay as its list declares itself (ADM-1, INS-6), read a page at a time with the
 * query as the list's reader kept it.
 *
 * A person's link in a row sets the person. It has no search, no orders, no built-in views, no report and
 * no stepping, since the operation takes none of them.
 */
final readonly class PaidList
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.instructorPay.paid';

    /** The operation that answers the list. */
    public const string OPERATION = 'listAllPersonPayments';

    /** The address's field of the person paid. */
    public const string PERSON = 'personId';

    /** The address's field of the first day paid. */
    public const string PAID_FROM = 'paidFrom';

    /** The address's field of the last day paid. */
    public const string PAID_UNTIL = 'paidUntil';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     */
    public function __construct(
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration.
     */
    public static function declaration(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            filters: [
                ListFilter::person(self::PERSON, 'Person')->shownFromStart(),
                ListFilter::days(self::PAID_FROM, self::PAID_UNTIL, 'Paid')->throughLastDay()->shownFromStart(),
            ],
        );
    }

    /**
     * A page of the payments.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): PersonPaymentList|Refusal
    {
        return $this->pool->listAllPersonPayments(
            personId: $query->get(self::PERSON),
            paidFrom: $query->get(self::PAID_FROM),
            paidUntil: $query->get(self::PAID_UNTIL),
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        )->answer();
    }
}
