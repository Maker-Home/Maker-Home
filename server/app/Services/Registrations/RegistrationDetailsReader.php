<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Events\RegistrationDetails;
use App\Contracts\People\Minors;
use App\Contracts\People\PersonRelationships;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Relationship;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Registrations\EventWaitlistEntry;
use App\Support\Api\Caller;
use App\Support\Events\RegistrationDetail;
use App\Support\Events\RegistrationOther;
use App\Support\Registrations\RegistrationCheckReads;
use Psr\Clock\ClockInterface;

/**
 * What events are to one person, as the calendar asks it (docs/design.md EVT-3, EVT-12, POR-8): the
 * registration they hold for each that was not canceled, or else whether the checks of registering would
 * pass for them alone now, and the first that would refuse; and, either way, what the event asks that they
 * have still to sign, which holds nothing back (R574, CNT-7), read once for every event asked of. A
 * registration held is given as its own read gives it to the caller ({@see RegistrationResources::reads()}), with
 * the read's tag (API-26): whether they may cancel it themselves now is the event's terms' own answer, the one
 * canceling keeps to (EVT-7), and what it rests on and what rests on it (CERT-5) and where it stands as a
 * no-show (EVT-21, EVT-22) are the read's. Every registration held on a page is built together, so a page of the
 * calendar costs as much for one as for many. It asks the same checks registering asks, so the calendar and
 * registering never disagree, outside any lock: a seat taken a moment later is refused at registering. Where a
 * purchase of seats they bought there is being paid, they may not register, and are told to wait for it. It
 * writes nothing.
 */
final readonly class RegistrationDetailsReader implements RegistrationDetails
{
    /**
     * @param  RegistrationReader  $registrations  The registrations held.
     * @param  RegistrationChecks  $checks  The checks of registering.
     * @param  RegistrationResources  $resources  Each registration held, as its read gives it.
     * @param  EventPurchases  $purchases  Where a purchase of seats they bought is being paid.
     * @param  WaitlistResources  $waitlist  Their places on waitlists.
     * @param  WaitlistOpenings  $openings  Whether a seat open is for the people waiting alone.
     * @param  WaitlistReader  $waitlistReader  The person's places on the waitlists of the events.
     * @param  PersonRelationships  $relationships  The other people the person may register, by the relationships the permission to register is given through.
     * @param  Minors  $minors  Whether each of them is under 18.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private RegistrationReader $registrations,
        private RegistrationChecks $checks,
        private RegistrationResources $resources,
        private EventPurchases $purchases,
        private WaitlistResources $waitlist,
        private WaitlistOpenings $openings,
        private WaitlistReader $waitlistReader,
        private PersonRelationships $relationships,
        private Minors $minors,
        private ClockInterface $clock,
    ) {}

    /**
     * What each event is to the person.
     *
     * @param  Person  $person  The person.
     * @param  list<Event>  $events  The events.
     * @param  Caller  $caller  The call, for which each registration held is built as its read builds it.
     * @return array<int, RegistrationDetail> By the events' row keys.
     */
    #[\Override]
    public function listForPerson(Person $person, array $events, Caller $caller): array
    {
        $eventKeys = array_map(static fn (Event $event): int => $event->id, $events);
        $live = $this->registrations->liveOfEvents($person->id, $eventKeys);
        $read = array_combine(array_keys($live), $this->resources->reads(array_values($live), $caller));
        $paying = $this->purchases->payingAt($person, $eventKeys);
        $standing = array_values($this->waitlistReader->standingOfEach($eventKeys, $person));
        $entries = [];
        foreach ($this->waitlist->of($standing) as $place => $answer) {
            $entries[$standing[$place]->event_id] = $answer;
        }
        $toSignOf = $this->checks->toSignOfEach($events, $person);
        // What the checks read is read once for the page, and what is read here already is given to them.
        $reads = new RegistrationCheckReads($events);
        $reads->live[$person->id] = array_fill_keys(array_keys($live), true);
        $reads->standing[$person->id] = array_combine(array_map(static fn (EventWaitlistEntry $entry): int => $entry->event_id, $standing), $standing);
        // A seat open is held for the people waiting only where someone waits, which one statement asks of the page.
        $waited = null;
        $details = [];
        foreach ($events as $event) {
            $toSign = $toSignOf[$event->id];
            if (isset($read[$event->id])) {
                $details[$event->id] = new RegistrationDetail($read[$event->id], false, null, $toSign, in_array($event->id, $paying, true), $entries[$event->id] ?? null);

                continue;
            }
            $underWay = in_array($event->id, $paying, true);
            $refusal = $underWay ? EventPurchases::paymentUnderWay() : $this->checks->firstRefusal($event, [$person], $person, reads: $reads);
            if ($refusal === null && in_array($event->id, $waited ??= $this->waitedAt($eventKeys), true)) {
                $refusal = $this->openings->refusal($event, isset($entries[$event->id]));
            }
            $details[$event->id] = new RegistrationDetail(null, $refusal === null, $refusal, $toSign, $underWay, $entries[$event->id] ?? null);
        }

        return $details;
    }

    /**
     * The other people the person may register for an event: those the permission function gives the
     * person a relationship to that the permission to register is given through, read now (PRM-15), the
     * person themselves left out; adults first, then by name, at most {@see RegistrationDetails::MOST_OTHERS}.
     * Each is asked the checks of registering alone, with the person as who registers them, sharing what
     * is read, so a household's list costs the same statements however many are on it. A person under 18
     * whom the event takes only with a guardian is told so here, as registering them alone would be.
     *
     * @param  Person  $person  The person, the caller.
     * @param  Event  $event  The event.
     * @param  bool  $walkIn  Whether the checks are asked with what an event walk-in code lifts (EVT-40).
     * @return list<RegistrationOther>
     */
    #[\Override]
    public function listOthers(Person $person, Event $event, bool $walkIn = false): array
    {
        $near = array_values(array_filter($this->relationships->getRelatedPeople($person->publicId()), static fn (Person $one): bool => $one->id !== $person->id));
        if ($near === []) {
            return [];
        }
        $given = Permission::EventsEventRegistrationMineCreate->builtInRelationships();
        $held = $this->relationships->getRelationshipsByPerson($person->publicId(), $near);
        $others = array_values(array_filter($near, static fn (Person $one): bool => array_intersect(array_map(static fn (Relationship $relationship): string => $relationship->value, $held[$one->id] ?? []), array_map(static fn (Relationship $relationship): string => $relationship->value, $given)) !== []));
        if ($others === []) {
            return [];
        }
        $ages = $this->minors->getAgesOnRecordByPerson($others);
        $now = $this->clock->now();
        $under18 = [];
        foreach ($others as $one) {
            $under18[$one->id] = $this->minors->isUnder18OnDate($ages[$one->id], $now);
        }
        usort($others, static fn (Person $one, Person $other): int => [$under18[$one->id], mb_strtolower($one->display_name), $one->id] <=> [$under18[$other->id], mb_strtolower($other->display_name), $other->id]);
        $others = array_slice($others, 0, RegistrationDetails::MOST_OTHERS);
        $reads = new RegistrationCheckReads([$event]);
        // What is read person by person (each one's block, the registrations each holds and their
        // guardians) is read once for them all.
        $this->checks->readAhead($others, $reads);
        $resources = [];
        foreach ($others as $one) {
            $resources[] = new RegistrationOther($one, $under18[$one->id], $this->checks->firstRefusal($event, [$one], $person, walkIn: $walkIn, reads: $reads));
        }

        return $resources;
    }

    /**
     * The events the person holds a registration for that is not canceled.
     *
     * @param  Person  $person  The person.
     * @return list<int> The events' row keys, each once.
     */
    #[\Override]
    public function listRegisteredEventKeys(Person $person): array
    {
        return $this->registrations->liveEventKeysOf($person->id);
    }

    /**
     * Until when the seats open at each event are for the people on its waiting list alone.
     *
     * @param  list<Event>  $events  The events.
     * @return array<int, \DateTimeImmutable> By the events' row keys; an event whose seats are open to anyone, or that has none open, is left out.
     */
    #[\Override]
    public function getWaitlistReservedUntilByEvent(array $events): array
    {
        $until = [];
        $waited = $this->waitedAt(array_map(static fn (Event $event): int => $event->id, $events));
        foreach (array_filter($events, static fn (Event $event): bool => in_array($event->id, $waited, true)) as $event) {
            $moment = $this->openings->reservedUntil($event);
            if ($moment !== null) {
                $until[$event->id] = $moment;
            }
        }

        return $until;
    }

    /**
     * The events among some where someone holds a place not ended on the waiting list: the only ones where
     * a seat open can be held for the people waiting ({@see WaitlistOpenings::reservedUntil()}), in one
     * statement for them all.
     *
     * @param  list<int>  $eventKeys  The events' row keys.
     * @return list<int> Their row keys, each once.
     */
    private function waitedAt(array $eventKeys): array
    {
        return $eventKeys === [] ? [] : array_values(array_map(intval(...), EventWaitlistEntry::query()->whereIn('event_id', $eventKeys)->whereNull('ended_at')->distinct()->pluck('event_id')->all()));
    }
}
