<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Calendar;

use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Calendar\ReadEventRequest;
use App\Http\Resources\Calendar\CalendarEvent;
use App\Models\Events\Event;
use App\Services\Events\EventAudiences;
use App\Services\Events\EventResources;
use App\Services\Includes\IncludeReader;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Read one event's page (docs/design.md EVT-2, EVT-12, EVT-16, R402, ADM-1, API-25): the event as the
 * calendar answers it. A draft and a private event are refused, naming the permission to read every event, to
 * every caller but one who reads every event; an id that names no event is not found. An event for members is answered to a caller outside its audience in the short form, its id,
 * title, audience, start and end, with the words that say who it is for, since its being there is no secret;
 * nothing else of it is given. A whole answer names the people who teach it, to everyone, and no other
 * person. A whole answer gives the event's terms, and to a signed-in caller what the event is to them:
 * registered, free to register, or what is missing, in the words registering would refuse with, and
 * whether they may take its attendance.
 *
 * A caller who reads every event, an admin who runs events by a role whose powers are live, their personal
 * token, or a key given the permission, reads any event whole, a draft and a private one included, with
 * the facts that manage it: its state, whether it is private, its online link, its length, when it was
 * recorded, made and published, its run, what its registrations open, whether its waiting list follows the
 * organization's, its instructors not certified to teach it, whether they may take its attendance, where it
 * is posted, and, to one who sees money or reads the tax table, how its instructors are paid and which of
 * its lines are set apart in a tax class. No other caller is given any of these, an online link included.
 *
 * A caller names in `include` what to give beside it (API-25, R577, R579): who is registered for it, the first
 * page of its roster, which listEventRegistrations goes on from. The answer then carries `included`, `includable`
 * and `includeWaiting`. An include the caller may not be given is left out, and the call is never refused for it.
 */
final readonly class ReadEvent
{
    /**
     * @param  EventResources  $resources  The answer.
     * @param  EventAudiences  $audiences  Whether the caller is a member, and whether they read every event, each asked once, and the stamp of a use where a draft or a private event is given.
     * @param  PersonRepository  $people  The person signed in.
     * @param  IncludeReader  $includes  Gives the includes named.
     */
    public function __construct(
        private EventResources $resources,
        private EventAudiences $audiences,
        private PersonRepository $people,
        private IncludeReader $includes,
    ) {}

    /**
     * The event.
     *
     * @param  ReadEventRequest  $request  The includes named, and the caller.
     * @param  Event  $eventId  The event the path names.
     * @return CalendarEvent|Refusal A refusal with code `permissionMissing` naming `events.event.view` for a draft or a
     *                               private event, to a caller who does not read every event.
     */
    public function __invoke(ReadEventRequest $request, Event $eventId): CalendarEvent|Refusal
    {
        $caller = Caller::of($request);
        $everyEvent = $this->audiences->readsEveryEvent($caller);
        if (! $everyEvent && ($eventId->published_at === null || $eventId->private)) {
            return RecordPermissions::notPermitted($request, Permission::EventsEventView);
        }
        if ($everyEvent) {
            $this->audiences->stampWhereHidden($caller, [$eventId]);
        }
        $viewer = $this->audiences->viewerOf($caller);
        $personId = $caller->signedInPersonId();
        $person = $personId === null ? null : $this->people->find($personId->value);

        $event = $this->resources->calendar([$eventId], $viewer, $person, byId: true, asking: $caller, everyEvent: $everyEvent, withOthers: true)[0];

        return $request->sentInclude() ? $event->withIncluded($this->includes->read($caller, $eventId, $eventId->publicId(), $request->includes())) : $event;
    }
}
