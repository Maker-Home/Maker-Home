<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorPay;

use App\Http\Requests\InstructorPay\ListPersonReimbursementRequestsRequest;
use App\Http\Resources\InstructorPay\ReimbursementRequestList;
use App\Models\People\Person;
use App\Services\InstructorPay\ReimbursementRequestAnswers;
use App\Services\InstructorPay\ReimbursementRequestReader;
use App\Support\Refusal;

/**
 * List one instructor's reimbursement requests (docs/design.md INS-12), oldest first: the class's card reads a
 * person's own on that class, and Your pay reads all of theirs, each with where it stands and the treasurer's
 * reason. A person reads their own; a role that reads instructor pay reads anyone's. Another person is refused
 * exactly as an id that names nobody is refused them (SEC-10).
 */
final readonly class ListPersonReimbursementRequests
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
     * One page of the person's requests.
     *
     * @param  ListPersonReimbursementRequestsRequest  $request  The filters and the page.
     * @param  Person  $personId  The person the path named.
     * @return ReimbursementRequestList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListPersonReimbursementRequestsRequest $request, Person $personId): ReimbursementRequestList|Refusal
    {
        $page = $this->reader->page($personId->public_id, $request->eventId(), $request->states(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new ReimbursementRequestList($this->answers->of($page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
