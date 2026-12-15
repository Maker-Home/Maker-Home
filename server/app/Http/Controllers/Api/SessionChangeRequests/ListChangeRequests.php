<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SessionChangeRequests;

use App\Http\Requests\SessionChangeRequests\ListSessionChangeRequestsRequest;
use App\Http\Resources\SessionChangeRequests\SessionChangeRequestList;
use App\Services\SessionChangeRequests\SessionChangeRequestReader;
use App\Services\SessionChangeRequests\SessionChangeRequestResources;
use App\Support\Refusal;

/**
 * List every request to move or cancel a session (docs/design.md EVT-11), newest first, for the admins who
 * run events: those waiting, or those of another state.
 */
final readonly class ListChangeRequests
{
    /**
     * @param  SessionChangeRequestReader  $reader  The requests.
     * @param  SessionChangeRequestResources  $resources  The answer for each.
     */
    public function __construct(
        private SessionChangeRequestReader $reader,
        private SessionChangeRequestResources $resources,
    ) {}

    /**
     * One page of the requests.
     *
     * @param  ListSessionChangeRequestsRequest  $request  The filter and the page.
     * @return SessionChangeRequestList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListSessionChangeRequestsRequest $request): SessionChangeRequestList|Refusal
    {
        $page = $this->reader->page(null, null, $request->state(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new SessionChangeRequestList($this->resources->of($page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
