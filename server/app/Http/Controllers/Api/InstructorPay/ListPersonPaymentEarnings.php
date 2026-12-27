<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorPay;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\InstructorPay\PersonEarningList;
use App\Models\InstructorPay\PersonPayment;
use App\Services\InstructorPay\PersonPaymentEarningsInclude;
use App\Support\Refusal;

/**
 * List the approved lines of earnings a person payment covers in full (INS-6), the oldest first. The payment's read
 * gives the first page as an include, and an admin's page of the payment and its void go on from its cursor.
 */
final readonly class ListPersonPaymentEarnings
{
    /**
     * @param  PersonPaymentEarningsInclude  $earnings  The lines of earnings, paged as the person payment's include pages them.
     */
    public function __construct(private PersonPaymentEarningsInclude $earnings) {}

    /**
     * One page of the lines of earnings.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  PersonPayment  $personPaymentId  The person payment the path named.
     * @return PersonEarningList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, PersonPayment $personPaymentId): PersonEarningList|Refusal
    {
        return $this->earnings->page($personPaymentId, $request->page());
    }
}
