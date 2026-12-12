<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Registrations\RegistrantList;
use App\Models\Events\Event;
use App\Services\Registrations\EventRegistrationsInclude;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List who is registered for an event, the roster (docs/design.md ADM-1, EVT-9, EVT-10, EVT-12): each
 * person's name, where their registration stands and what they have left to sign of what the event
 * asks, whether they attended, their no-show marks and their mark of completion, the first registered
 * first, canceled ones included. An instructor of the class is given every person, and only what taking
 * attendance needs; anyone else who reads the roster is given every person too. Its pages are read as the
 * event's include of them reads its first ({@see EventRegistrationsInclude::page()}).
 */
final readonly class ListEventRegistrations
{
    /**
     * @param  EventRegistrationsInclude  $registrations  The pages of the roster, as the event's include reads its first.
     */
    public function __construct(private EventRegistrationsInclude $registrations) {}

    /**
     * One page of who is registered.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Event  $eventId  The event the path named.
     * @return RegistrantList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Event $eventId): RegistrantList|Refusal
    {
        return $this->registrations->page($eventId, $request->page(), Caller::of($request));
    }
}
