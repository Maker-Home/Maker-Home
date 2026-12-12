<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Contracts\People\PersonRepository;
use App\Http\Controllers\Api\Calendar\ReadEvent;
use App\Http\Resources\Calendar\CalendarEvent;
use App\Models\Events\Event;
use App\Support\Api\Caller;

/**
 * Events as reading one gives it to the caller ({@see ReadEvent}, docs/design.md API-25, ADM-1), for an
 * event's writes, which answer the event as its read does, and for the check of a write's `If-Match`, which
 * is checked against that answer. A caller who reads every event is answered each whole, with the facts that
 * manage it; any other caller as the calendar answers them. Building the answer stamps no use of a role
 * (PRM-8).
 */
final readonly class EventReadResources
{
    /**
     * @param  EventResources  $resources  The calendar's answers.
     * @param  EventAudiences  $audiences  Whether the caller is a member, and whether they read every event.
     * @param  PersonRepository  $people  The person signed in.
     */
    public function __construct(
        private EventResources $resources,
        private EventAudiences $audiences,
        private PersonRepository $people,
    ) {}

    /**
     * Events a write has just made or changed, each as reading it gives it to the caller.
     *
     * @param  list<Event>  $events  The events.
     * @param  Caller  $caller  Who is calling.
     * @param  bool  $submitted  Whether the caller has just submitted the events' attendance, and so is told when.
     * @return list<CalendarEvent> In the order given.
     */
    public function of(array $events, Caller $caller, bool $submitted = false): array
    {
        return $this->getResources($events, $caller, $this->audiences->readsEveryEvent($caller), $submitted);
    }

    /**
     * An event as reading it gives it to the caller; null where the read is refused them: a draft or a
     * private event to a caller who does not read every event.
     *
     * @param  Event  $event  The event.
     * @param  Caller  $caller  Who is calling.
     */
    public function readable(Event $event, Caller $caller): ?CalendarEvent
    {
        $everyEvent = $this->audiences->readsEveryEvent($caller);
        if (! $everyEvent && ($event->published_at === null || $event->private)) {
            return null;
        }

        return $this->getResources([$event], $caller, $everyEvent)[0];
    }

    /**
     * The answers, each read by its id.
     *
     * @param  list<Event>  $events  The events.
     * @param  Caller  $caller  Who is calling.
     * @param  bool  $everyEvent  Whether the caller reads every event.
     * @param  bool  $submitted  Whether the caller has just submitted the events' attendance.
     * @return list<CalendarEvent> In the order given.
     */
    private function getResources(array $events, Caller $caller, bool $everyEvent, bool $submitted = false): array
    {
        $personId = $caller->signedInPersonId();
        $person = $personId === null ? null : $this->people->find($personId->value);

        return $this->resources->calendar($events, $this->audiences->viewerOf($caller), $person, byId: true, asking: $caller, submitted: $submitted, everyEvent: $everyEvent, withOthers: true);
    }
}
