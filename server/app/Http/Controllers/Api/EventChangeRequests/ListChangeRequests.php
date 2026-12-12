<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\EventChangeRequests;

use App\Http\Requests\EventChangeRequests\ListEventChangeRequestsRequest;
use App\Http\Resources\EventChangeRequests\EventChangeRequestList;
use App\Services\EventChangeRequests\EventChangeRequestReader;
use App\Services\EventChangeRequests\EventChangeRequestResources;
use App\Support\Refusal;

/**
 * List every request to move or cancel a class (docs/design.md EVT-11), newest first, for the admins who
 * run events: those waiting, or those of another state.
 */
final readonly class ListChangeRequests
{
    /**
     * @param  EventChangeRequestReader  $reader  The requests.
     * @param  EventChangeRequestResources  $resources  The answer for each.
     */
    public function __construct(
        private EventChangeRequestReader $reader,
        private EventChangeRequestResources $resources,
    ) {}

    /**
     * One page of the requests.
     *
     * @param  ListEventChangeRequestsRequest  $request  The filter and the page.
     * @return EventChangeRequestList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListEventChangeRequestsRequest $request): EventChangeRequestList|Refusal
    {
        $page = $this->reader->page(null, null, $request->state(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new EventChangeRequestList($this->resources->of($page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
