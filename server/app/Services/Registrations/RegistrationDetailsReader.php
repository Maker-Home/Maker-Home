<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\People\Minors;
use App\Contracts\People\PersonRelationships;
use App\Contracts\Sessions\RegistrationDetails;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Relationship;
use App\Models\People\Person;
use App\Models\Registrations\SessionWaitlistEntry;
use App\Models\Sessions\Session;
use App\Support\Api\Caller;
use App\Support\Registrations\RegistrationCheckReads;
use App\Support\Sessions\RegistrationDetail;
use App\Support\Sessions\RegistrationOther;
use Psr\Clock\ClockInterface;

/**
 * What sessions are to one person, as the calendar asks it (docs/design.md EVT-3, EVT-12, POR-8): the
 * registration they hold for each that was not canceled, or else whether the checks of registering would
 * pass for them alone now, and the first that would refuse; and, either way, what the session asks that they
 * have still to sign, which holds nothing back (R574, CNT-7), read once for every session asked of. A
 * registration held is given as its own read gives it to the caller ({@see RegistrationResources::reads()}), with
 * the read's tag (API-26): whether they may cancel it themselves now is the session's terms' own answer, the one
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
     * @param  SessionPurchases  $purchases  Where a purchase of seats they bought is being paid.
     * @param  WaitlistResources  $waitlist  Their places on waitlists.
     * @param  WaitlistOpenings  $openings  Whether a seat open is for the people waiting alone.
     * @param  WaitlistReader  $waitlistReader  The person's places on the waitlists of the sessions.
     * @param  PersonRelationships  $relationships  The other people the person may register, by the relationships the permission to register is given through.
     * @param  Minors  $minors  Whether each of them is under 18.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private RegistrationReader $registrations,
        private RegistrationChecks $checks,
        private RegistrationResources $resources,
        private SessionPurchases $purchases,
        private WaitlistResources $waitlist,
        private WaitlistOpenings $openings,
        private WaitlistReader $waitlistReader,
        private PersonRelationships $relationships,
        private Minors $minors,
        private ClockInterface $clock,
    ) {}

    /**
     * What each session is to the person.
     *
     * @param  Person  $person  The person.
     * @param  list<Session>  $sessions  The sessions.
     * @param  Caller  $caller  The call, for which each registration held is built as its read builds it.
     * @return array<int, RegistrationDetail> By the sessions' row keys.
     */
    #[\Override]
    public function listForPerson(Person $person, array $sessions, Caller $caller): array
    {
        $sessionKeys = array_map(static fn (Session $session): int => $session->id, $sessions);
        $live = $this->registrations->liveOfSessions($person->id, $sessionKeys);
        $read = array_combine(array_keys($live), $this->resources->reads(array_values($live), $caller));
        $paying = $this->purchases->payingAt($person, $sessionKeys);
        $standing = array_values($this->waitlistReader->standingOfEach($sessionKeys, $person));
        $entries = [];
        foreach ($this->waitlist->of($standing) as $place => $answer) {
            $entries[$standing[$place]->session_id] = $answer;
        }
        $toSignOf = $this->checks->toSignOfEach($sessions, $person);
        // What the checks read is read once for the page, and what is read here already is given to them.
        $reads = new RegistrationCheckReads($sessions);
        $reads->live[$person->id] = array_fill_keys(array_keys($live), true);
        $reads->standing[$person->id] = array_combine(array_map(static fn (SessionWaitlistEntry $entry): int => $entry->session_id, $standing), $standing);
        // A seat open is held for the people waiting only where someone waits, which one statement asks of the page.
        $waited = null;
        $details = [];
        foreach ($sessions as $session) {
            $toSign = $toSignOf[$session->id];
            if (isset($read[$session->id])) {
                $details[$session->id] = new RegistrationDetail($read[$session->id], false, null, $toSign, in_array($session->id, $paying, true), $entries[$session->id] ?? null);

                continue;
            }
            $underWay = in_array($session->id, $paying, true);
            $refusal = $underWay ? SessionPurchases::paymentUnderWay() : $this->checks->firstRefusal($session, [$person], $person, reads: $reads);
            if ($refusal === null && in_array($session->id, $waited ??= $this->waitedAt($sessionKeys), true)) {
                $refusal = $this->openings->refusal($session, isset($entries[$session->id]));
            }
            $details[$session->id] = new RegistrationDetail(null, $refusal === null, $refusal, $toSign, $underWay, $entries[$session->id] ?? null);
        }

        return $details;
    }

    /**
     * The other people the person may register for a session: those the permission function gives the
     * person a relationship to that the permission to register is given through, read now (PRM-15), the
     * person themselves left out; adults first, then by name, at most {@see RegistrationDetails::MOST_OTHERS}.
     * Each is asked the checks of registering alone, with the person as who registers them, sharing what
     * is read, so a household's list costs the same statements however many are on it. A person under 18
     * whom the session takes only with a guardian is told so here, as registering them alone would be.
     *
     * @param  Person  $person  The person, the caller.
     * @param  Session  $session  The session.
     * @param  bool  $walkIn  Whether the checks are asked with what a walk-in code lifts (EVT-40).
     * @return list<RegistrationOther>
     */
    #[\Override]
    public function listOthers(Person $person, Session $session, bool $walkIn = false): array
    {
        $near = array_values(array_filter($this->relationships->getRelatedPeople($person->publicId()), static fn (Person $one): bool => $one->id !== $person->id));
        if ($near === []) {
            return [];
        }
        $given = Permission::EventsRegistrationMineCreate->builtInRelationships();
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
        $reads = new RegistrationCheckReads([$session]);
        // What is read person by person (each one's block, the registrations each holds and their
        // guardians) is read once for them all.
        $this->checks->readAhead($others, $reads);
        $resources = [];
        foreach ($others as $one) {
            $resources[] = new RegistrationOther($one, $under18[$one->id], $this->checks->firstRefusal($session, [$one], $person, walkIn: $walkIn, reads: $reads));
        }

        return $resources;
    }

    /**
     * The sessions the person holds a registration for that is not canceled.
     *
     * @param  Person  $person  The person.
     * @return list<int> The sessions' row keys, each once.
     */
    #[\Override]
    public function listRegisteredSessionKeys(Person $person): array
    {
        return $this->registrations->liveSessionKeysOf($person->id);
    }

    /**
     * Until when the seats open at each session are for the people on its waiting list alone.
     *
     * @param  list<Session>  $sessions  The sessions.
     * @return array<int, \DateTimeImmutable> By the sessions' row keys; a session whose seats are open to anyone, or that has none open, is left out.
     */
    #[\Override]
    public function getWaitlistReservedUntilBySession(array $sessions): array
    {
        $until = [];
        $waited = $this->waitedAt(array_map(static fn (Session $session): int => $session->id, $sessions));
        foreach (array_filter($sessions, static fn (Session $session): bool => in_array($session->id, $waited, true)) as $session) {
            $moment = $this->openings->reservedUntil($session);
            if ($moment !== null) {
                $until[$session->id] = $moment;
            }
        }

        return $until;
    }

    /**
     * The sessions among some where someone holds a place not ended on the waiting list: the only ones where
     * a seat open can be held for the people waiting ({@see WaitlistOpenings::reservedUntil()}), in one
     * statement for them all.
     *
     * @param  list<int>  $sessionKeys  The sessions' row keys.
     * @return list<int> Their row keys, each once.
     */
    private function waitedAt(array $sessionKeys): array
    {
        return $sessionKeys === [] ? [] : array_values(array_map(intval(...), SessionWaitlistEntry::query()->whereIn('session_id', $sessionKeys)->whereNull('ended_at')->distinct()->pluck('session_id')->all()));
    }
}
