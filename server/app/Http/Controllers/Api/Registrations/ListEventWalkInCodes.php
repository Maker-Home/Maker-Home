<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Registrations\EventWalkInCodeList;
use App\Models\Events\Event;
use App\Services\Registrations\EventWalkInCodeResources;
use App\Services\Registrations\EventWalkInCodes;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List an event's walk-in codes (docs/design.md EVT-40), newest first, each with where it stands, who made
 * it and the registrations made with it once used: to an instructor of the event and an admin who reads its
 * roster.
 */
final readonly class ListEventWalkInCodes
{
    /**
     * @param  EventWalkInCodes  $codes  The codes.
     * @param  EventWalkInCodeResources  $resources  The answer for each.
     */
    public function __construct(
        private EventWalkInCodes $codes,
        private EventWalkInCodeResources $resources,
    ) {}

    /**
     * One page of the event's codes.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Event  $eventId  The event the path names.
     * @return EventWalkInCodeList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Event $eventId): EventWalkInCodeList|Refusal
    {
        $page = $this->codes->page($eventId, $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new EventWalkInCodeList($this->resources->listed($page->items, Caller::of($request), $eventId), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
