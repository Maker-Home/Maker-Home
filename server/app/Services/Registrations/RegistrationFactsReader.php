<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\EventGround\RegistrationFacts;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Registrations\EventWaitlistEntry;
use App\Support\Api\Caller;
use App\Support\EventGround\RegistrationFact;
use App\Support\Registrations\RegistrationCheckReads;

/**
 * What events are to one person, as the calendar asks it (docs/design.md EVT-3, EVT-12, POR-8): the
 * registration they hold for each that was not canceled, or else whether the checks of registering would
 * pass for them alone now, and the first that would refuse; and, either way, what the event asks that they
 * have still to sign, which holds nothing back (R574, CNT-7), read once for every event asked of. A
 * registration held is given as its own read gives it to the caller ({@see RegistrationAnswers::reads()}), with
 * the read's tag (API-26): whether they may cancel it themselves now is the event's terms' own answer, the one
 * canceling keeps to (EVT-7), and what it rests on and what rests on it (CERT-5) and where it stands as a
 * no-show (EVT-21, EVT-22) are the read's. Every registration held on a page is built together, so a page of the
 * calendar costs as much for one as for many. It asks the same checks registering asks, so the calendar and
 * registering never disagree, outside any lock: a seat taken a moment later is refused at registering. Where a
 * purchase of seats they bought there is being paid, they may not register, and are told to wait for it. It
 * writes nothing.
 */
final readonly class RegistrationFactsReader implements RegistrationFacts
{
    /**
     * @param  RegistrationReader  $registrations  The registrations held.
     * @param  RegistrationChecks  $checks  The checks of registering.
     * @param  RegistrationAnswers  $answers  Each registration held, as its read gives it.
     * @param  EventPurchases  $purchases  Where a purchase of seats they bought is being paid.
     * @param  WaitlistAnswers  $waitlist  Their places on waitlists.
     * @param  WaitlistOpenings  $openings  Whether a seat open is for the people waiting alone.
     * @param  WaitlistReader  $waitlistReader  The person's places on the waitlists of the events.
     */
    public function __construct(
        private RegistrationReader $registrations,
        private RegistrationChecks $checks,
        private RegistrationAnswers $answers,
        private EventPurchases $purchases,
        private WaitlistAnswers $waitlist,
        private WaitlistOpenings $openings,
        private WaitlistReader $waitlistReader,
    ) {}

    /**
     * What each event is to the person.
     *
     * @param  Person  $person  The person.
     * @param  list<Event>  $events  The events.
     * @param  Caller  $caller  The call, for which each registration held is built as its read builds it.
     * @return array<int, RegistrationFact> By the events' row keys.
     */
    #[\Override]
    public function forPerson(Person $person, array $events, Caller $caller): array
    {
        $eventKeys = array_map(static fn (Event $event): int => $event->id, $events);
        $live = $this->registrations->liveOfEvents($person->id, $eventKeys);
        $read = array_combine(array_keys($live), $this->answers->reads(array_values($live), $caller));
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
        $facts = [];
        foreach ($events as $event) {
            $toSign = $toSignOf[$event->id];
            if (isset($read[$event->id])) {
                $facts[$event->id] = new RegistrationFact($read[$event->id], false, null, $toSign, in_array($event->id, $paying, true), $entries[$event->id] ?? null);

                continue;
            }
            $underWay = in_array($event->id, $paying, true);
            $refusal = $underWay ? EventPurchases::paymentUnderWay() : $this->checks->firstRefusal($event, [$person], $person, reads: $reads);
            if ($refusal === null && in_array($event->id, $waited ??= $this->waitedAt($eventKeys), true)) {
                $refusal = $this->openings->refusal($event, isset($entries[$event->id]));
            }
            $facts[$event->id] = new RegistrationFact(null, $refusal === null, $refusal, $toSign, $underWay, $entries[$event->id] ?? null);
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

    /**
     * Until when the seats open at each event are for the people on its waiting list alone.
     *
     * @param  list<Event>  $events  The events.
     * @return array<int, \DateTimeImmutable> By the events' row keys; an event whose seats are open to anyone, or that has none open, is left out.
     */
    #[\Override]
    public function reservedForWaitlistUntil(array $events): array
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
