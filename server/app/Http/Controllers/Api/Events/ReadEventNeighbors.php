<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Events;

use App\Contracts\Events\RegistrationDetails;
use App\Contracts\People\PersonRepository;
use App\Http\Requests\Events\ReadEventNeighborsRequest;
use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Models\Events\Event;
use App\Services\Events\EventAudiences;
use App\Services\Events\EventLists;
use App\Services\Events\EventRules;
use App\Services\Lists\DayRanges;
use App\Support\Api\Caller;

/**
 * Read where an event stands in the list of events (docs/design.md ADM-1, R526, API-25): the events before
 * and after it under the list's own span, states, filters and order, as listing events gives them to the
 * caller, its place and the total, so that an event's page can step through the list it was opened from,
 * drafts and private events included where the list holds them. Each neighbor is named by its title. The
 * list is worked out afresh and nothing is kept. An event that is no longer in the list keeps its place by
 * its own first meeting.
 */
final readonly class ReadEventNeighbors
{
    /**
     * @param  EventLists  $lists  The list.
     * @param  EventRules  $rules  Each neighbor's title, a class's its course's name.
     * @param  EventAudiences  $audiences  Whether the caller is a member, and whether they read every event, as the list asks them.
     * @param  PersonRepository  $people  The person signed in.
     * @param  RegistrationDetails  $registrations  The events the caller is registered for, for the filter of their own.
     * @param  DayRanges  $ranges  Resolves a preset of days.
     */
    public function __construct(
        private EventLists $lists,
        private EventRules $rules,
        private EventAudiences $audiences,
        private PersonRepository $people,
        private RegistrationDetails $registrations,
        private DayRanges $ranges,
    ) {}

    /**
     * The event's place.
     *
     * @param  ReadEventNeighborsRequest  $request  The list's span and filters.
     * @param  Event  $eventId  The event the path named.
     */
    public function __invoke(ReadEventNeighborsRequest $request, Event $eventId): ListNeighbors
    {
        $caller = Caller::of($request);
        $personId = $caller->signedInPersonId();
        $person = $personId === null ? null : $this->people->find($personId->value);
        $filter = $request->filter($this->ranges);
        $own = $filter->mine && $person !== null ? $this->registrations->listRegisteredEventKeys($person) : [];
        $neighbors = $this->lists->calendarNeighbors($filter, $eventId, $this->audiences->viewerOf($caller)->isMember(), $own, $this->audiences->readsEveryEvent($caller));
        $rules = $this->rules->of(array_values(array_filter([$neighbors->previous, $neighbors->next], static fn (mixed $event): bool => $event instanceof Event)));

        return ListNeighbors::of($neighbors->map(static fn (Event $event): ListNeighbor => new ListNeighbor($event->publicId(), $rules[$event->id]->title)));
    }
}
