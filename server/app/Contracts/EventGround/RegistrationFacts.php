<?php

declare(strict_types=1);

namespace App\Contracts\EventGround;

use App\Models\Events\Event;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\EventGround\RegistrationFact;

/**
 * What events are to one person, as the calendar asks it of the registrations part (docs/design.md EVT-3,
 * EVT-12, POR-8): whether the person holds a registration for each, where it stands, and whether they may
 * register now, with what is missing in the server's own words. It writes nothing, and the calendar reaches
 * registrations through it alone.
 */
interface RegistrationFacts
{
    /**
     * What each event is to the person.
     *
     * @param  Person  $person  The person, the caller of the calendar.
     * @param  list<Event>  $events  The events.
     * @param  Caller  $caller  The call, for which each registration held is built as its read builds it.
     * @return array<int, RegistrationFact> By the events' row keys, every event given among them.
     */
    public function forPerson(Person $person, array $events, Caller $caller): array;

    /**
     * The events a person holds a registration for that is not canceled, for the calendar's filter of the
     * caller's own.
     *
     * @param  Person  $person  The person.
     * @return list<int> The events' row keys, each once.
     */
    public function heldEventKeys(Person $person): array;

    /**
     * Until when the seats open at each event are for the people on its waiting list alone, where its
     * waiting list tells everyone (EVT-31).
     *
     * @param  list<Event>  $events  The events.
     * @return array<int, \DateTimeImmutable> By the events' row keys; an event whose seats are open to anyone, or that has none open, is left out.
     */
    public function reservedForWaitlistUntil(array $events): array;
}
