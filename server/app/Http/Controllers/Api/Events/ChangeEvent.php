<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Events;

use App\Http\Requests\Events\ChangeEventRequest;
use App\Http\Requests\Events\EventAccessFields;
use App\Http\Resources\Calendar\CalendarEvent;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\EventListings\EventListingChoices;
use App\Services\Events\EventAccessPlaces;
use App\Services\Events\EventRanges;
use App\Services\Events\EventReadResources;
use App\Services\Events\EventRepository;
use App\Services\People\PersonViews;
use App\Support\Api\Caller;
use App\Support\Events\EventAccess;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Change an event (docs/design.md EVT-1, EVT-5, EVT-8, EVT-12, EVT-25, EVT-28, EVT-29): its facts, its start,
 * its end, the areas it books and its place. Only what is sent changes. A published event given another
 * start, end, area or place keeps the move with its reason, which its registrants are told, and an event
 * that holds attendance keeps its start and its end. A published event is
 * never made private, and a canceled one changes no more. A draft given a course, or another course, is
 * refused while anyone named on it is not on that course's list of instructors (CERT-11); the refusal
 * names them only where the caller may see each of their names (SEC-10). A change to a published event
 * announces `event.changed` with the fields that changed. Where it is posted is sent whole and replaces
 * every choice before (EVT-13, EVT-38). With a range, the facts sent are given to this and following events
 * or all events of its run as one (EVT-15), each changed as one event is, its times and areas moved by its
 * own distance in days from this one, those that have started, are canceled or hold attendance left as
 * they are; where a run is posted is set on its first event alone.
 *
 * What its registrations open (EVT-34, EVT-39, D122, D285), where sent, replaces each event's whole, as a
 * course's does: the areas whose readers it opens and the tools, the window around the event, whether an
 * outside door waits for an instructor and the doors kept unlocked. Each area and tool is one the caller may
 * see, or one already on the event the path names and sent as it stands there; another is refused exactly as one that does not exist is refused the caller, before anything is written. It follows the range as
 * the other facts do, but for a place the caller may not see, which stays on each event as that event holds it, and its change is written apart from theirs, so it is a line of the audit trail of its
 * own. It announces nothing. It stores what was set and decides nothing: whether a reader lets a person in is
 * the access decision's. The facts and the access are one change: a refusal of either changes neither.
 *
 * It answers the event as reading it gives it to the caller.
 */
final readonly class ChangeEvent
{
    /**
     * @param  EventRanges  $ranges  The event, or the range of its run, changed.
     * @param  EventRepository  $repository  What the event's registrations open now, whose places the caller may not see a save keeps as they stand.
     * @param  EventAccessPlaces  $places  Finds each place its registrations open and asks whether the caller reaches it.
     * @param  EventReadResources  $resources  The answer, as reading the event gives it to the caller.
     * @param  PersonViews  $views  Whether the caller reaches a person a refusal would name.
     * @param  EventListingChoices  $choices  Where it is posted.
     * @param  ConnectionResolverInterface  $connections  The transaction its facts and its choices are written in. Its default connection is asked at each call.
     */
    public function __construct(
        private EventRanges $ranges,
        private EventRepository $repository,
        private EventAccessPlaces $places,
        private EventReadResources $resources,
        private PersonViews $views,
        private EventListingChoices $choices,
        private ConnectionResolverInterface $connections,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangeEventRequest  $request  What changes.
     * @param  Event  $eventId  The event the path names.
     * @return CalendarEvent|Refusal A refusal: `eventCanceled`; `privateNotPublished` naming `audience`;
     *                               `unknownReference`, `currencyRefused`, `ageBandUnknown` or `invalidArgument`
     *                               naming the fact at fault; `unknownReference` naming the field of an
     *                               area or a tool of `access` not on record, retired, or not the caller's
     *                               to see; `invalidArgument` naming a door's time longer than the setting
     *                               allows; `notCourseInstructor` naming `courseId`;
     *                               `invalidArgument` naming `listingChoices` for a repeat, and
     *                               `unknownReference` naming the choice of a place that is no option of it;
     *                               `invalidArgument` naming `range` for an event of no run, or a range of more
     *                               than 400 events; `eventEnded` for times given to an event that is over;
     *                               `invalidArgument` naming `reason` for a published event moved with none;
     *                               `attendanceTaken` for an event that holds attendance given another start or
     *                               end; `areaClash`, unless a double booking is allowed.
     */
    public function __invoke(ChangeEventRequest $request, Event $eventId): CalendarEvent|Refusal
    {
        $caller = Caller::of($request);
        $choices = $request->listingChoices();
        $sent = $request->access();
        $access = $sent === null ? null : $this->places->resolve($caller, $sent, EventAccessFields::FIELD.'.', $this->repository->accessOf([$eventId])[$eventId->id]);
        if ($access instanceof Refusal) {
            return $access;
        }
        $event = $this->connections->connection()->transaction(function () use ($request, $eventId, $caller, $choices, $access): Event|Refusal {
            $locked = $choices === null ? null : $this->choices->locked($eventId);
            if ($locked !== null) {
                $refused = $this->choices->refusal($locked, $choices);
                if ($refused !== null) {
                    return $refused;
                }
            }
            $keep = $access === null ? null : fn (EventAccess $own, EventAccess $resolved): EventAccess|Refusal => $this->places->keep($caller, $resolved, $own, EventAccessFields::FIELD.'.');
            $event = $this->ranges->change($eventId, $request->range(), $request->getDetails(), fn (Person $person): bool => $this->views->mayAddress($person, $caller), $access, $keep, $request->schedule(), $request->allowDoubleBooking());
            if ($event instanceof Event && $locked !== null) {
                $this->choices->write($locked, $choices);
            }

            return $event;
        });

        return $event instanceof Refusal ? $event : $this->resources->of([$event], $caller)[0];
    }
}
