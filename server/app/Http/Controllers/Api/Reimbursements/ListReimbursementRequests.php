<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Reimbursements;

use App\Http\Requests\Reimbursements\ListReimbursementRequestsRequest;
use App\Http\Resources\Reimbursements\ReimbursementRequestList;
use App\Services\Reimbursements\ReimbursementRequestReader;
use App\Services\Reimbursements\ReimbursementRequestResources;
use App\Support\Refusal;

/**
 * List every reimbursement request (PAY-76, PAY-78), oldest first: what waits is what is so now, and a
 * filter by person, by session, by way and by state narrows it. A role that reads reimbursements reads them.
 */
final readonly class ListReimbursementRequests
{
    /**
     * @param  ReimbursementRequestReader  $reader  The requests.
     * @param  ReimbursementRequestResources  $resources  The answer for each.
     */
    public function __construct(
        private ReimbursementRequestReader $reader,
        private ReimbursementRequestResources $resources,
    ) {}

    /**
     * One page of the requests.
     *
     * @param  ListReimbursementRequestsRequest  $request  The filters and the page.
     * @return ReimbursementRequestList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListReimbursementRequestsRequest $request): ReimbursementRequestList|Refusal
    {
        $page = $this->reader->page($request->personId(), $request->sessionId(), $request->onSession(), $request->way(), $request->states(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new ReimbursementRequestList($this->resources->of($page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
