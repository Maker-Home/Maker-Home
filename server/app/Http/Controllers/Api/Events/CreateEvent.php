<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Events;

use App\Http\Middleware\ResolveInputIds;
use App\Http\Requests\Events\CreateEventRequest;
use App\Http\Requests\Events\EventAccessFields;
use App\Http\Resources\Calendar\CalendarEvent;
use App\Models\Events\Event;
use App\Services\EventListings\EventListingChoices;
use App\Services\Events\EventAccessPlaces;
use App\Services\Events\EventReadResources;
use App\Services\Events\EventRepository;
use App\Support\Api\Caller;
use App\Support\Api\InputRecords;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Make an event (docs/design.md EVT-1, EVT-5, EVT-12, EVT-15, EVT-25, EVT-26, EVT-28, EVT-29): a draft, or
 * a private event, which holds its area and is never published. What the call leaves out is filled from a
 * previous event where one is named, else from the course, and is then the event's own. Every meeting holds
 * its area, and one at a time another event holds the area is answered as a double booking, naming that
 * event, and saved only where the caller says to save it anyway. Where it is posted when it is published is
 * written with it, or taken from the previous event where none is sent (EVT-13, EVT-38). What its registrations
 * open is sent as a change sends it (EVT-34), each area and tool one the caller may see. The idempotency key
 * is required, so an event sent twice is made once.
 *
 * It answers the event as reading it gives it to the caller.
 */
final readonly class CreateEvent
{
    /**
     * @param  EventRepository  $repository  The events.
     * @param  EventReadResources  $resources  The answer, as reading the event gives it to the caller.
     * @param  EventListingChoices  $choices  Where it is posted.
     * @param  ConnectionResolverInterface  $connections  The transaction the event and its choices are written in. Its default connection is asked at each call.
     * @param  EventAccessPlaces  $places  Finds each place its registrations open and asks whether the caller reaches it.
     */
    public function __construct(
        private EventRepository $repository,
        private EventReadResources $resources,
        private EventListingChoices $choices,
        private ConnectionResolverInterface $connections,
        private EventAccessPlaces $places,
    ) {}

    /**
     * Make it.
     *
     * @param  CreateEventRequest  $request  The event, and the request, which names the caller.
     * @return CalendarEvent|Refusal A refusal: `unknownReference` naming the field for a previous event, a
     *                               category, a course or an area not on record or retired;
     *                               `currencyRefused` naming the price; `ageBandUnknown` naming
     *                               `ageLines`; `invalidArgument` for no category, or a meeting with no end and
     *                               no length to take it from; `areaClash` naming the event that holds the
     *                               area and its time; `unknownReference` naming an area or a tool of
     *                               `access` not on record, retired or not the caller's to see, or the choice of a place
     *                               that is no option of it; `unavailable` where the previous event's
     *                               picture, which the event begins with a copy of, cannot be read or kept now.
     */
    public function __invoke(CreateEventRequest $request): CalendarEvent|Refusal
    {
        $choices = $request->listingChoices();
        $refused = $choices === null ? null : $this->choices->refusal(null, $choices);
        if ($refused !== null) {
            return $refused;
        }
        $from = InputRecords::of($request)->one('fromEventId', Event::class);
        if ($request->fromEventId() !== null && $from === null) {
            return ResolveInputIds::unknown('fromEventId');
        }
        $sent = $request->access();
        $access = $sent === null ? null : $this->places->resolve(Caller::of($request), $sent, EventAccessFields::FIELD.'.', null);
        if ($access instanceof Refusal) {
            return $access;
        }
        $event = $this->connections->connection()->transaction(function () use ($request, $choices, $from, $access): Event|Refusal {
            $event = $this->repository->create($request->getDetails(), $from, $request->place(), $request->meetings(), $request->allowDoubleBooking(), access: $access);
            if ($event instanceof Event && $choices !== null) {
                $this->choices->write($event, $choices);
            } elseif ($event instanceof Event && $from !== null) {
                $this->choices->copy($event, $from);
            }

            return $event;
        });

        return $event instanceof Refusal ? $event : $this->resources->of([$event], Caller::of($request))[0];
    }
}
