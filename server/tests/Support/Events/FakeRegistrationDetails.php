<?php

declare(strict_types=1);

namespace Tests\Support\Events;

use App\Contracts\Events\RegistrationDetails;
use App\Enums\Events\RegistrationState;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Events\RegistrationDetail;
use App\Support\Events\RegistrationOther;

/**
 * What events are to one person, as a test sets it ({@see RegistrationDetails}): each fact a test gives with
 * {@see set()}, by the event and the person; an event it gave none for is one the person holds no
 * registration for and may register for.
 */
final class FakeRegistrationDetails implements RegistrationDetails
{
    /** @var array<string, RegistrationDetail> By the person's row key and the event's, joined by a colon. */
    private array $details = [];

    /**
     * Set what one event is to one person.
     *
     * @param  Person  $person  The person.
     * @param  Event  $event  The event.
     * @param  RegistrationDetail  $detail  What it is to them.
     */
    public function set(Person $person, Event $event, RegistrationDetail $detail): RegistrationDetail
    {
        $this->details[$person->id.':'.$event->id] = $detail;

        return $detail;
    }

    /**
     * What each event is to the person, as set.
     *
     * @param  Person  $person  The person.
     * @param  list<Event>  $events  The events.
     * @param  Caller  $caller  The call, which the facts set do not depend on.
     * @return array<int, RegistrationDetail> By the events' row keys.
     */
    #[\Override]
    public function listForPerson(Person $person, array $events, Caller $caller): array
    {
        $details = [];
        foreach ($events as $event) {
            $details[$event->id] = $this->details[$person->id.':'.$event->id] ?? new RegistrationDetail(null, true, null);
        }

        return $details;
    }

    /**
     * The events a test set a registration for, for the person.
     *
     * @param  Person  $person  The person.
     * @return list<int> The events' row keys.
     */
    #[\Override]
    public function listRegisteredEventKeys(Person $person): array
    {
        $keys = [];
        foreach ($this->details as $joined => $detail) {
            [$personKey, $eventKey] = array_map('intval', explode(':', $joined));
            if ($personKey === $person->id && $detail->registration !== null && $detail->registration->state !== RegistrationState::Canceled) {
                $keys[] = $eventKey;
            }
        }

        return $keys;
    }

    /**
     * No event's seats are for its waiting list alone.
     *
     * @param  list<Event>  $events  The events.
     * @return array<int, \DateTimeImmutable> None.
     */
    #[\Override]
    public function getWaitlistReservedUntilByEvent(array $events): array
    {
        return [];
    }

    /**
     * Nobody else is registered by the person.
     *
     * @param  Person  $person  The person.
     * @param  Event  $event  The event.
     * @param  bool  $walkIn  Whether a code's lifts are asked.
     * @return list<RegistrationOther> None.
     */
    #[\Override]
    public function listOthers(Person $person, Event $event, bool $walkIn = false): array
    {
        return [];
    }
}
