<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorPay;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\InstructorPay\InstructorPaymentList;
use App\Models\People\Person;
use App\Services\InstructorPay\InstructorPaymentAnswers;
use App\Services\InstructorPay\InstructorPaymentReader;
use App\Support\Refusal;

/**
 * List the payments made to one instructor (docs/design.md INS-6): each, the newest day paid first, voided
 * ones among them, with the lines it covers. A person reads their own; a role that sees money reads
 * anyone's. A person the caller may not be given is refused exactly as an id that names nobody is refused
 * them (SEC-10, R129).
 */
final readonly class ListPersonInstructorPayments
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
     * One page of the person's payments.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Person  $personId  The person the path named.
     * @return InstructorPaymentList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Person $personId): InstructorPaymentList|Refusal
    {
        $page = $this->reader->page($personId->public_id, null, null, $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new InstructorPaymentList($this->answers->of($page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
