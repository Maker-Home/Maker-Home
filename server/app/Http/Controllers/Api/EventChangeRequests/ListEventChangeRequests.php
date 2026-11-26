<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\EventChangeRequests;

use App\Contracts\People\PersonRecords;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\EventChangeRequests\EventChangeRequestList;
use App\Models\Events\Event;
use App\Services\EventChangeRequests\EventChangeRequestAnswers;
use App\Services\EventChangeRequests\EventChangeRequestReader;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List the requests to move or cancel one class (docs/design.md EVT-11), newest first: every one to an
 * admin who runs events, and to an instructor of the class only those they asked.
 */
final readonly class ListEventChangeRequests
{
    /**
     * @param  EventChangeRequestReader  $reader  The requests.
     * @param  EventChangeRequestAnswers  $answers  The answer for each.
     * @param  PermissionAnswer  $permissions  Whether the caller reads every request.
     * @param  PersonRecords  $people  The caller's person.
     */
    public function __construct(
        private EventChangeRequestReader $reader,
        private EventChangeRequestAnswers $answers,
        private PermissionAnswer $permissions,
        private PersonRecords $people,
    ) {}

    /**
     * One page of the class's requests.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Event  $eventId  The class the path names.
     * @return EventChangeRequestList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Event $eventId): EventChangeRequestList|Refusal
    {
        $caller = Caller::of($request);
        $askedBy = null;
        if ($this->permissions->holdsForEveryRecord($caller, Permission::EventsEventChangeRequestView) !== true) {
            $signedIn = $caller->signedInPersonId();
            $askedBy = ($signedIn === null ? null : $this->people->find($signedIn->value))->id ?? 0;
        }
        $page = $this->reader->page($eventId, $askedBy, null, $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new EventChangeRequestList($this->answers->of($page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
