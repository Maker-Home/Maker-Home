<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorPay;

use App\Http\Requests\InstructorPay\ListReimbursementRequestsRequest;
use App\Http\Resources\InstructorPay\ReimbursementRequestList;
use App\Services\InstructorPay\ReimbursementRequestAnswers;
use App\Services\InstructorPay\ReimbursementRequestReader;
use App\Support\Refusal;

/**
 * List every reimbursement request (docs/design.md INS-10, INS-12): the treasurer's Waiting tab reads those
 * that wait, filtered by the tab's bar, oldest first, what waits being what is so now; a filter by instructor,
 * by class and by state narrows it. A role that reads instructor pay reads them.
 */
final readonly class ListReimbursementRequests
{
    /**
     * @param  ReimbursementRequestReader  $reader  The requests.
     * @param  ReimbursementRequestAnswers  $answers  The answer for each.
     */
    public function __construct(
        private ReimbursementRequestReader $reader,
        private ReimbursementRequestAnswers $answers,
    ) {}

    /**
     * One page of the requests.
     *
     * @param  ListReimbursementRequestsRequest  $request  The filters and the page.
     * @return ReimbursementRequestList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListReimbursementRequestsRequest $request): ReimbursementRequestList|Refusal
    {
        $page = $this->reader->page($request->personId(), $request->eventId(), $request->states(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new ReimbursementRequestList($this->answers->of($page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
