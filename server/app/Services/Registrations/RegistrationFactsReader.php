<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\EventGround\RegistrationFacts;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Support\EventGround\RegistrationFact;

/**
 * What events are to one person, as the calendar asks it (docs/design.md EVT-3, EVT-12, POR-8): the
 * registration they hold for each that was not canceled, or else whether the checks of registering would
 * pass for them alone now, and the first that would refuse, with the agreement to sign where that is what
 * is missing. It asks the same checks registering asks, so
 * the calendar and registering never disagree, outside any lock: a seat taken a moment later is refused
 * at registering. It writes nothing.
 */
final readonly class RegistrationFactsReader implements RegistrationFacts
{
    /**
     * @param  RegistrationReader  $registrations  The registrations held.
     * @param  RegistrationChecks  $checks  The checks of registering.
     */
    public function __construct(
        private RegistrationReader $registrations,
        private RegistrationChecks $checks,
    ) {}

    /**
     * What each event is to the person.
     *
     * @param  Person  $person  The person.
     * @param  list<Event>  $events  The events.
     * @return array<int, RegistrationFact> By the events' row keys.
     */
    #[\Override]
    public function forPerson(Person $person, array $events): array
    {
        $live = $this->registrations->liveOfEvents($person->id, array_map(static fn (Event $event): int => $event->id, $events));
        $facts = [];
        foreach ($events as $event) {
            $held = $live[$event->id] ?? null;
            if ($held !== null) {
                $facts[$event->id] = new RegistrationFact($held->public_id, $held->state(), false, null);

                continue;
            }
            $refusal = $this->checks->firstRefusal($event, [$person], $person, false);
            $agreement = $refusal === null ? null : $this->checks->missingAgreement($event, $refusal);
            $facts[$event->id] = new RegistrationFact(null, null, $refusal === null, $refusal, $agreement['key'] ?? null, $agreement['versionNumber'] ?? null);
        }

        return $facts;
    }

    /**
     * The events the person holds a registration for that is not canceled.
     *
     * @param  Person  $person  The person.
     * @return list<int> The events' row keys, each once.
     */
    #[\Override]
    public function heldEventKeys(Person $person): array
    {
        return $this->registrations->liveEventKeysOf($person->id);
    }
}
