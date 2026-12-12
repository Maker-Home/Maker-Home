<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\EventChangeRequests;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\EventChangeRequests\EventChangeRequestList;
use App\Models\Events\Event;
use App\Services\EventChangeRequests\EventChangeRequestReader;
use App\Services\EventChangeRequests\EventChangeRequestResources;
use App\Services\EventChangeRequests\EventChangeRequestVisibility;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List the requests to move or cancel one class (docs/design.md EVT-11), newest first: every one to an
 * admin who runs events, and to an instructor of the class only those they asked ({@see EventChangeRequestVisibility}).
 */
final readonly class ListEventChangeRequests
{
    /**
     * @param  EventChangeRequestReader  $reader  The requests.
     * @param  EventChangeRequestResources  $resources  The answer for each.
     * @param  EventChangeRequestVisibility  $visibility  Whose requests the caller is given.
     */
    public function __construct(
        private EventChangeRequestReader $reader,
        private EventChangeRequestResources $resources,
        private EventChangeRequestVisibility $visibility,
    ) {}

    /**
     * One page of the class's requests.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Event  $eventId  The class the path names.
     * @return EventChangeRequestList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Event $eventId): EventChangeRequestList|Refusal
    {
        $page = $this->reader->page($eventId, $this->visibility->askedBy(Caller::of($request)), null, $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new EventChangeRequestList($this->resources->of($page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
