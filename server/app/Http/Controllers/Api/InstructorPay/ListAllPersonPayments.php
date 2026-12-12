<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorPay;

use App\Http\Requests\InstructorPay\ListAllPersonPaymentsRequest;
use App\Http\Resources\InstructorPay\PersonPaymentList;
use App\Services\InstructorPay\PersonPaymentReader;
use App\Services\InstructorPay\PersonPaymentResources;
use App\Support\Refusal;

/**
 * List the person payments (docs/design.md INS-6): every payment, the newest day paid first, voided
 * ones among them, for one instructor and between two days where asked, each with the lines it covers in
 * full. Given to a role that sees money; a person reads their own through their own list.
 */
final readonly class ListAllPersonPayments
{
    /**
     * @param  PersonPaymentReader  $reader  The payments.
     * @param  PersonPaymentResources  $resources  The answer for each.
     */
    public function __construct(
        private PersonPaymentReader $reader,
        private PersonPaymentResources $resources,
    ) {}

    /**
     * One page of the payments.
     *
     * @param  ListAllPersonPaymentsRequest  $request  The filters and the page.
     * @return PersonPaymentList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListAllPersonPaymentsRequest $request): PersonPaymentList|Refusal
    {
        $page = $this->reader->page($request->personId(), $request->paidFrom(), $request->paidUntil(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new PersonPaymentList($this->resources->of($page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
