<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Http\Requests\Registrations\ListEventCheckInsRequest;
use App\Http\Resources\Registrations\EventCheckInList;
use App\Models\Events\Event;
use App\Services\Registrations\CheckIns;
use App\Services\Registrations\RegistrationResources;
use App\Services\Registrations\RosterAuthorization;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List a class's check-ins, newest first (docs/design.md EVT-9, POR-12), for the teacher card and the
 * roster's page: at every meeting, or at one asked for, each with who, how many guests they bring, when
 * they arrived and were checked in, what they have left to sign and whether they came late or left early. A caller who
 * reads the roster as an instructor of the class is given every person by name and nothing more of them;
 * anyone else who reads the roster is given every person too, as a reference ({@see RosterAuthorization::shown()}). A meeting of another event lists nothing.
 */
final readonly class ListEventCheckIns
{
    /**
     * @param  CheckIns  $checkIns  The check-ins.
     * @param  RegistrationResources  $resources  The answer for each.
     * @param  RosterAuthorization  $authorization  Whose check-ins the caller is given.
     */
    public function __construct(
        private CheckIns $checkIns,
        private RegistrationResources $resources,
        private RosterAuthorization $authorization,
    ) {}

    /**
     * One page of the check-ins.
     *
     * @param  ListEventCheckInsRequest  $request  The meeting and the page.
     * @param  Event  $eventId  The class the path names.
     * @return EventCheckInList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListEventCheckInsRequest $request, Event $eventId): EventCheckInList|Refusal
    {
        $meetingId = $request->meetingId();
        $meeting = $meetingId === null ? null : $this->checkIns->meeting($meetingId, $eventId);
        if ($meetingId !== null && $meeting === null) {
            $none = Page::empty($request->page());

            return new EventCheckInList([], null, null, $none->totalSize, $none->totalSizeIsMore);
        }
        $caller = Caller::of($request);
        $page = $this->checkIns->page($eventId, $meeting, $request->page(), fn (array $registrations): array => $this->authorization->shown($caller, $eventId, $registrations));
        if ($page instanceof Refusal) {
            return $page;
        }

        return new EventCheckInList($this->resources->checkIns($eventId, $page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
