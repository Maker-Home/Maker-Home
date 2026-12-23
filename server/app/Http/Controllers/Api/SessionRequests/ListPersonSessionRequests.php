<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SessionRequests;

use App\Http\Requests\SessionRequests\ListSessionRequestsRequest;
use App\Http\Resources\SessionRequests\SessionRequestList;
use App\Models\People\Person;
use App\Services\Programs\Programs;
use App\Services\SessionRequests\SessionRequestReader;
use App\Services\SessionRequests\SessionRequestResources;
use App\Support\Refusal;

/**
 * List a person's session requests (EVT-17), newest first, filtered by program, status, or whether each is a
 * suggestion: for the person themselves, and for an admin who runs events.
 */
final readonly class ListPersonSessionRequests
{
    /**
     * @param  SessionRequestReader  $reader  The requests.
     * @param  SessionRequestResources  $resources  The answer for each.
     * @param  Programs  $programs  The program a filter names.
     */
    public function __construct(
        private SessionRequestReader $reader,
        private SessionRequestResources $resources,
        private Programs $programs,
    ) {}

    /**
     * One page of the person's requests.
     *
     * @param  ListSessionRequestsRequest  $request  The filters and the page.
     * @param  Person  $personId  The person the path names.
     * @return SessionRequestList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListSessionRequestsRequest $request, Person $personId): SessionRequestList|Refusal
    {
        $programId = $request->programId();
        $page = $this->reader->page($personId, $programId === null ? null : ($this->programs->record($programId)->id ?? 0), $request->status(), $request->suggestion(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new SessionRequestList($this->resources->of($page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
