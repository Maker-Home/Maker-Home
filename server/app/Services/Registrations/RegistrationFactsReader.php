<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\EventGround\RegistrationFacts;
use App\Http\Resources\Registrations\RegistrationNoShow;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Registrations\EventWaitlistEntry;
use App\Models\Registrations\Registration;
use App\Services\Events\EventBook;
use App\Services\Memberships\MembershipDays;
use App\Support\EventGround\RegistrationFact;

/**
 * What events are to one person, as the calendar asks it (docs/design.md EVT-3, EVT-12, POR-8): the
 * registration they hold for each that was not canceled, or else whether the checks of registering would
 * pass for them alone now, and the first that would refuse; and, either way, the agreement the event asks
 * that they have still to sign, which holds nothing back (R574). For a registration held, whether they may
 * cancel it themselves now is the event's terms' own answer, the one canceling keeps to (EVT-7). It asks the same checks registering asks,
 * so the calendar and registering never disagree, outside any lock: a seat taken a moment later is refused
 * at registering. Where a purchase of seats they bought there is being paid, they may not register, and
 * are told to wait for it. For a registration held, what it rests on and what rests on it, read once for
 * every event asked of (CERT-5). For a registration held that is a no-show, where it stands on the ladder
 * and for an appeal (EVT-21, EVT-22), as its own read answers it ({@see RegistrationNoShows}): asked only
 * of the registrations held at events whose attendance is submitted, since only those can be no-shows, all
 * of them together, so a page of the calendar costs as much for one as for many and nothing more where
 * none is. It writes nothing.
 */
final readonly class RegistrationFactsReader implements RegistrationFacts
{
    /**
     * @param  RegistrationReader  $registrations  The registrations held.
     * @param  RegistrationChecks  $checks  The checks of registering.
     * @param  EventBook  $events  The events' meetings, for their terms.
     * @param  RegistrationTermsReader  $terms  The terms that hold for each registration held, which say until when a person cancels it.
     * @param  MembershipDays  $days  Now.
     * @param  EventPurchases  $purchases  Where a purchase of seats they bought is being paid.
     * @param  WaitlistAnswers  $waitlist  Their places on waitlists.
     * @param  WaitlistOpenings  $openings  Whether a seat open is for the people waiting alone.
     * @param  OnItsWayAnswers  $onItsWay  What each registration held rests on, and what rests on it.
     * @param  AttendanceReader  $attendance  Whether each registration held at an event whose attendance is submitted was a no-show.
     * @param  RegistrationNoShows  $noShows  Where each no-show stands on the ladder and for an appeal.
     */
    public function __construct(
        private RegistrationReader $registrations,
        private RegistrationChecks $checks,
        private EventBook $events,
        private RegistrationTermsReader $terms,
        private MembershipDays $days,
        private EventPurchases $purchases,
        private WaitlistAnswers $waitlist,
        private WaitlistOpenings $openings,
        private OnItsWayAnswers $onItsWay,
        private AttendanceReader $attendance,
        private RegistrationNoShows $noShows,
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
        $registeredFor = array_values(array_filter($events, static fn (Event $event): bool => isset($live[$event->id])));
        $byKey = [];
        foreach ($registeredFor as $event) {
            $byKey[$event->id] = $event;
        }
        $terms = $this->terms->of(array_values($live), $byKey, $this->events->meetingsOf($registeredFor));
        $onItsWay = $this->onItsWay->ofEach(array_values($live));
        $noShows = $this->noShowsOf($person, $live, $byKey);
        $now = $this->days->now();
        $paying = $this->purchases->payingAt($person, array_map(static fn (Event $event): int => $event->id, $events));
        $standing = EventWaitlistEntry::query()->where('person_id', $person->id)->whereNull('ended_at')->whereIn('event_id', array_map(static fn (Event $event): int => $event->id, $events))->get()->all();
        $entries = [];
        foreach ($this->waitlist->of(array_values($standing)) as $place => $answer) {
            $entries[$standing[$place]->event_id] = $answer;
        }
        $facts = [];
        foreach ($events as $event) {
            $held = $live[$event->id] ?? null;
            $toSign = $this->checks->toSign($event, $person);
            if ($held !== null) {
                $mayCancel = $terms[$held->id]->personMayCancelAt($now);
                $facts[$event->id] = new RegistrationFact($held->public_id, $held->state(), false, null, $toSign['documentId'] ?? null, $toSign['versionNumber'] ?? null, $mayCancel, in_array($event->id, $paying, true), $entries[$event->id] ?? null, $onItsWay[$held->id]['restsOn'], $onItsWay[$held->id]['heldUp'], $terms[$held->id]->fullRefundUntil, $noShows[$held->id] ?? null);

                continue;
            }
            $underWay = in_array($event->id, $paying, true);
            $refusal = $underWay ? EventPurchases::paymentUnderWay() : ($this->checks->firstRefusal($event, [$person], $person) ?? $this->openings->refusal($event, isset($entries[$event->id])));
            $facts[$event->id] = new RegistrationFact(null, null, $refusal === null, $refusal, $toSign['documentId'] ?? null, $toSign['versionNumber'] ?? null, false, $underWay, $entries[$event->id] ?? null);
        }

        return $facts;
    }

    /**
     * The registrations held that are no-shows, as their own read answers each: asked only of those at an
     * event whose attendance is submitted.
     *
     * @param  Person  $person  The person who holds them.
     * @param  array<int, Registration>  $live  The registrations held, by the event's row key.
     * @param  array<int, Event>  $events  Their events, by row key.
     * @return array<int, RegistrationNoShow> By the registration's row key; one that is no no-show is left out.
     */
    private function noShowsOf(Person $person, array $live, array $events): array
    {
        $submitted = array_values(array_filter($live, static fn (Registration $registration): bool => ($events[$registration->event_id] ?? null)?->attendance_submitted_at !== null));
        if ($submitted === []) {
            return [];
        }

        return $this->noShows->of($submitted, $this->attendance->of($submitted), [$person->id => $person]);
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
        $waited = array_map(intval(...), EventWaitlistEntry::query()->whereIn('event_id', array_map(static fn (Event $event): int => $event->id, $events))->whereNull('ended_at')->distinct()->pluck('event_id')->all());
        foreach (array_filter($events, static fn (Event $event): bool => in_array($event->id, $waited, true)) as $event) {
            $moment = $this->openings->reservedUntil($event);
            if ($moment !== null) {
                $until[$event->id] = $moment;
            }
        }

        return $until;
    }
}
