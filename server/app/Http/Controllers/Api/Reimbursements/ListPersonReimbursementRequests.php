<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Reimbursements;

use App\Http\Requests\Reimbursements\ListPersonReimbursementRequestsRequest;
use App\Http\Resources\Reimbursements\ReimbursementRequestList;
use App\Models\People\Person;
use App\Services\Reimbursements\ReimbursementRequestReader;
use App\Services\Reimbursements\ReimbursementRequestResources;
use App\Support\Refusal;

/**
 * List one person's reimbursement requests (docs/design.md PAY-78), oldest first: Billing reads all of theirs,
 * the session's card a person's own on that class, and Your pay all of theirs, each with where it stands and the
 * treasurer's reason. A person reads their own; a role that reads reimbursements reads anyone's. Another person is refused
 * exactly as an id that names nobody is refused them (SEC-10).
 */
final readonly class ListPersonReimbursementRequests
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
     * One page of the person's requests.
     *
     * @param  ListPersonReimbursementRequestsRequest  $request  The filters and the page.
     * @param  Person  $personId  The person the path named.
     * @return ReimbursementRequestList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListPersonReimbursementRequestsRequest $request, Person $personId): ReimbursementRequestList|Refusal
    {
        $page = $this->reader->page($personId->public_id, $request->sessionId(), null, null, $request->states(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new ReimbursementRequestList($this->resources->of($page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
