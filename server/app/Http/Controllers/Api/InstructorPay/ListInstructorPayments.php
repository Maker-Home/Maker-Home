<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorPay;

use App\Http\Requests\InstructorPay\ListInstructorPaymentsRequest;
use App\Http\Resources\InstructorPay\InstructorPaymentList;
use App\Services\InstructorPay\InstructorPaymentAnswers;
use App\Services\InstructorPay\InstructorPaymentReader;
use App\Support\Refusal;

/**
 * List the payments to instructors (docs/design.md INS-6): every payment, the newest day paid first, voided
 * ones among them, for one instructor and between two days where asked, each with the lines it covers in
 * full. Given to a role that sees money; a person reads their own through their own list.
 */
final readonly class ListInstructorPayments
{
    /**
     * @param  InstructorPaymentReader  $reader  The payments.
     * @param  InstructorPaymentAnswers  $answers  The answer for each.
     */
    public function __construct(
        private InstructorPaymentReader $reader,
        private InstructorPaymentAnswers $answers,
    ) {}

    /**
     * One page of the payments.
     *
     * @param  ListInstructorPaymentsRequest  $request  The filters and the page.
     * @return InstructorPaymentList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListInstructorPaymentsRequest $request): InstructorPaymentList|Refusal
    {
        $page = $this->reader->page($request->personId(), $request->paidFrom(), $request->paidUntil(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new InstructorPaymentList($this->answers->of($page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
