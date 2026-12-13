<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\NoShows\RegistrationBlocks;
use App\Contracts\People\AddressOnFile;
use App\Contracts\People\GuardianshipRepository;
use App\Contracts\People\Minors;
use App\Contracts\People\PersonAges;
use App\Contracts\People\SuspensionRepository;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Events\AgeLine;
use App\Enums\Events\EventAudience;
use App\Enums\Events\EventPriceFor;
use App\Enums\Events\EventRegistration;
use App\Enums\Events\EventState;
use App\Http\Resources\Registrations\CheckInToSign;
use App\Models\Certifications\Certification;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Models\Registrations\EventWaitlistEntry;
use App\Services\Agreements\AgreementSignatures;
use App\Services\Agreements\AskedAgreements;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Courses\CourseCertifications;
use App\Services\Events\EventAgreements;
use App\Services\Events\EventDays;
use App\Services\Events\EventRepository;
use App\Services\Events\EventSeats;
use App\Services\Events\EventTermsReader;
use App\Services\Memberships\MembershipDays;
use App\Support\Api\StandardRefusals;
use App\Support\Events\AgeLines;
use App\Support\Events\EventRuleSet;
use App\Support\Events\EventsForMembers;
use App\Support\Events\GuestRule;
use App\Support\Events\PricingLevelDetails;
use App\Support\Events\SeatsTaken;
use App\Support\PeopleSets\PeopleSets;
use App\Support\Refusal;
use App\Support\Registrations\ClassSeat;
use App\Support\Registrations\RegistrationCheckReads;
use App\Support\Registrations\SeatCharge;
use App\Support\Registrations\TypedAttendee;

/**
 * The checks of registering for an event (docs/design.md EVT-3, EVT-6, EVT-12, AGE-6, AGR-4; proposal N5
 * of the plan), in their order, each refusing in plain words with what is missing and how to get it: that
 * people register for the event here and registration is open; the audience, for an event for members;
 * the age line of each person's band on the day of the first meeting, a person with no date of birth on
 * record taken as in the oldest band unless an age saved in its place, or the band a plan added them as, says they are under
 * 18, a person who comes with a guardian
 * coming with one registered in the same call; the certifications a class's course requires before
 * registering, each person judged by their own holdings and registrations, a certification on its way
 * counting as held (CERT-5), and at a class of a refresher course the certifications it refreshes, each
 * held in a state that can still be renewed (CERT-7), neither of which an admin's registration is asked;
 * that nobody is registered twice; and the seats.
 *
 * Right after the event's own check comes the block from registering for missed classes (EVT-21): each
 * person who would hold a seat is refused while an approved block of theirs holds, whatever a walk-in code
 * or an admin's registration lifts, and the blocks are read once for a call. A blocked guardian still
 * registers a child who is not blocked. Where a caller nobody signed in types an email, the records that
 * address is on file for ({@see AddressOnFile}) are asked the same, and a block of any of them refuses the
 * address in words that give no reason and name nobody (EVT-4). Nothing a person holds already is
 * touched. Beside the block, each person who would hold a seat is refused while they are suspended
 * (MEM-10), whoever registers them, a walk-in code and an admin's registration included: in words that
 * say they cannot register and until when, where the suspension has an end, and never why, but to an
 * admin, who is told to lift it first.
 *
 * An event walk-in code (EVT-40) is one input of these checks, `walkIn`, which both ways of registering
 * pass with a code that works, and the check before a purchase with one is paid passes too. It lifts
 * registration that has closed, an event that has started or ended, a full event or a seat open for the
 * waiting list alone, a certification the course requires, and an event for members. It lifts nothing
 * else: a canceled event, a draft, a private one and one not registered for here, the age line, a
 * guardian and a date of birth, and a person registered already are asked as ever.
 *
 * Whether a person has signed what the event asks holds no registration back (EVT-12, AGR-4, AGR-5, CNT-7):
 * the agreements its place requires, and each a class's course carries ({@see self::askedOf()}). Nothing is
 * refused because a place lists none: then none is asked. A person who has not signed
 * registers, and each is named as still to sign ({@see self::toSign()}), to be signed on a page of its own
 * then or later and checked when they arrive.
 *
 * It writes nothing. Its answers are relied on only inside the transaction that holds the event's lock,
 * where the seats cannot change under them; the calendar asks them outside one, as a forecast. What the
 * checks read is read once for a call, through {@see RegistrationCheckReads}: for the one event a call
 * checks, or, given one, for every event of a page the calendar asks them of for one person, so a page
 * costs the statements of one event and every event is answered by the same checks.
 */
final readonly class RegistrationChecks
{
    /** The counter of the seats the waitlist asks, which a holder of an offer is not counted against. */
    public const string WAITLIST_SEATS = 'waitlistSeats';

    /**
     * @param  EventRepository  $events  An event's meetings and age lines.
     * @param  EventTermsReader  $terms  When registration closes.
     * @param  SeatsTaken  $seats  The seats taken.
     * @param  RegistrationReader  $registrations  Who is registered already.
     * @param  PeopleSets  $sets  Who is a member in good standing or in grace.
     * @param  PersonAges  $ages  A person's age on a day, and the bands.
     * @param  GuardianshipRepository  $guardians  A person's guardians on record.
     * @param  MembershipDays  $days  The moment now.
     * @param  WaitlistReader  $waitlist  The seats a place on the waitlist with an offer may take.
     * @param  CourseCertifications  $certifications  What a class's course requires, and what a person lacks of it.
     * @param  CertificationsOnTheWay  $onItsWay  What a person lacks of it that is not on its way either.
     * @param  RegistrationBlocks  $blocks  The blocks from registering that hold.
     * @param  AddressOnFile  $onFile  The records an address typed is on file for.
     * @param  EventDays  $eventDays  The organization's day a block ends on.
     * @param  CertificationHoldings  $holdings  Which certifications a person holds that can still be renewed, for a refresher.
     * @param  EventAgreements  $asked  What an event asks to be signed.
     * @param  AgreementSignatures  $signatures  Whether a person is current in each of some agreements, asked once.
     * @param  AskedAgreements  $askedOfPeople  Which of what an event asks is asked of each person.
     * @param  SuspensionRepository  $suspensions  Who of the people asked of is suspended now, and until when.
     * @param  MembershipStatuses  $statuses  Where each of the people asked of stands now, read for them all at once.
     * @param  Minors  $minors  Whether a person with no date of birth is under 18 by an age saved in its place.
     */
    public function __construct(
        private EventRepository $events,
        private EventTermsReader $terms,
        private SeatsTaken $seats,
        private RegistrationReader $registrations,
        private PeopleSets $sets,
        private PersonAges $ages,
        private GuardianshipRepository $guardians,
        private MembershipDays $days,
        private WaitlistReader $waitlist,
        private CourseCertifications $certifications,
        private CertificationsOnTheWay $onItsWay,
        private RegistrationBlocks $blocks,
        private AddressOnFile $onFile,
        private EventDays $eventDays,
        private CertificationHoldings $holdings,
        private EventAgreements $asked,
        private AgreementSignatures $signatures,
        private AskedAgreements $askedOfPeople,
        private SuspensionRepository $suspensions,
        private MembershipStatuses $statuses,
        private Minors $minors,
    ) {}

    /**
     * The first check that refuses some people registering together, in the order of proposal N5; null
     * where none does.
     *
     * @param  Event  $event  The event.
     * @param  list<Person>  $people  Who would be registered, the person the call names first.
     * @param  ?Person  $registrar  Who registers them; null for an integration key.
     * @param  int  $guestCount  How many guests the first person brings.
     * @param  bool  $certificationsAsked  Whether what a class's course requires is asked; false for an admin's registration alone.
     * @param  bool  $lock  Whether the earlier registrations that give a certification on its way are taken for share, as they are where a seat is given; false for a read, which locks nothing.
     * @param  bool  $walkIn  Whether an event walk-in code that works lets the person in, lifting what it lifts.
     * @param  bool  $offerOfPerson  Whether the offer the seats may take is the one the person the call names holds, as where an admin or a key registers them; false for the registrar's own.
     * @param  ?RegistrationCheckReads  $reads  What is read for a page of events the event is among, read once for them all; null to read it for this event alone.
     * @return ?Refusal `registrationNotHere`, `eventCanceled`, `eventEnded` or `registrationClosed` for
     *                  the event; `registrationBlocked` (for a block, and for another person suspended), `notInGoodStanding` for oneself suspended or to an admin,
     *                  `audienceExcludes`, `ageLineExcludes`, `guardianNeeded` or `certificationRequired` naming
     *                  the person; `guestsNotAllowed` naming `guestCount` for more guests than it takes;
     *                  `alreadyRegistered`; `eventFull` for the people and the guests together.
     */
    public function firstRefusal(Event $event, array $people, ?Person $registrar, int $guestCount = 0, bool $certificationsAsked = true, bool $lock = false, bool $walkIn = false, bool $offerOfPerson = false, ?RegistrationCheckReads $reads = null): ?Refusal
    {
        $reads = self::readsOf($event, $reads);
        $meetings = $this->meetingsIn($reads, $event);
        $refusal = $this->open($event, $meetings, $walkIn) ?? $this->blockedRefusal($people, $registrar, ! $certificationsAsked, reads: $reads)
            ?? $this->suspendedRefusal($people, $registrar, ! $certificationsAsked, $reads);
        if ($refusal !== null) {
            return $refusal;
        }
        foreach ($walkIn ? [] : $people as $place => $person) {
            $refusal = $this->audience($event, $person, $registrar, $place, $reads);
            if ($refusal !== null) {
                return $refusal;
            }
        }
        $lines = $this->rulesIn($reads, $event)->whoCanCome->ageLines;
        foreach ($people as $place => $person) {
            $refusal = $this->ageLine($lines, $this->bandStart($person, $meetings, $reads), $person, $registrar, $people, $place, $meetings, $reads);
            if ($refusal !== null) {
                return $refusal;
            }
        }
        if ($certificationsAsked && ! $walkIn) {
            $refusal = $this->certificationsRefusal($event, $people, $registrar, $lock, $reads);
            if ($refusal !== null) {
                return $refusal;
            }
        }
        $refusal = $this->guestsRefusal($event, $guestCount);
        if ($refusal !== null) {
            return $refusal;
        }

        $waiting = $offerOfPerson ? ($people[0] ?? null) : $registrar;

        return $this->twiceOrFull($event, $people, $registrar, $guestCount, $waiting === null ? null : $this->liveOfferIn($reads, $event, $waiting), $walkIn, $reads);
    }

    /**
     * The reads of a call: those given, where the event is among their events, and otherwise new ones for
     * the event alone.
     *
     * @param  Event  $event  The event the call checks.
     * @param  ?RegistrationCheckReads  $reads  The reads given; null for none.
     */
    private static function readsOf(Event $event, ?RegistrationCheckReads $reads): RegistrationCheckReads
    {
        return $reads !== null && in_array($event->id, $reads->eventKeys(), true) ? $reads : new RegistrationCheckReads([$event]);
    }

    /**
     * An event's meetings, the first first, read for every event of the reads the first time.
     *
     * @param  RegistrationCheckReads  $reads  The reads of the call.
     * @param  Event  $event  The event, among them.
     * @return list<EventMeeting>
     */
    private function meetingsIn(RegistrationCheckReads $reads, Event $event): array
    {
        $reads->meetings ??= $this->events->meetingsOf($reads->events);

        return $reads->meetings[$event->id] ?? [];
    }

    /**
     * What an event is and who can come, read for every event of the reads the first time.
     *
     * @param  RegistrationCheckReads  $reads  The reads of the call.
     * @param  Event  $event  The event, among them.
     */
    private function rulesIn(RegistrationCheckReads $reads, Event $event): EventRuleSet
    {
        $reads->rules ??= $this->events->rulesOfEach($reads->events);

        return $reads->rules[$event->id];
    }

    /**
     * The place a person holds at an event with an offer whose time is ahead, as {@see WaitlistReader::liveOfferOf()}
     * answers it, their places at every event of the reads read the first time; null for none.
     *
     * @param  RegistrationCheckReads  $reads  The reads of the call.
     * @param  Event  $event  The event, among them.
     * @param  Person  $person  The person.
     */
    private function liveOfferIn(RegistrationCheckReads $reads, Event $event, Person $person): ?EventWaitlistEntry
    {
        $reads->standing[$person->id] ??= $this->waitlist->standingOfEach($reads->eventKeys(), $person);
        $entry = $reads->standing[$person->id][$event->id] ?? null;

        return $entry !== null && $this->waitlist->offerLive($entry) ? $entry : null;
    }

    /**
     * The first check that refuses seats bought by a buyer not on record, asked of the people as typed, in
     * the same order: the event; the audience, which nobody typed is in; each one's age line by the day of
     * birth typed, a child coming with a guardian where the buyer attends, as their guardian;
     * and the seats. Nobody typed is registered already, so that check is not asked.
     *
     * @param  Event  $event  The event.
     * @param  list<TypedAttendee>  $attendees  Who would be registered, as typed: the buyer first where they attend, then each child.
     * @param  bool  $buyerAttends  Whether the buyer takes a seat, and so comes as each child's guardian.
     * @param  int  $guestCount  How many guests the buyer brings.
     * @param  ?EventWaitlistEntry  $offer  The place on the waitlist whose offer the seats take; null for none.
     * @param  bool  $walkIn  Whether an event walk-in code that works lets the buyer in, lifting what it lifts.
     * @param  ?string  $email  The email the buyer typed; null for none.
     * @return ?Refusal As {@see firstRefusal()}, naming the field of the person typed; `emailRefused` for an
     *                  address on file for a person a block holds for; never `alreadyRegistered`;
     *                  `certificationRequired` wherever the class's course requires any, since nobody typed
     *                  holds one, but with a walk-in code.
     */
    public function firstRefusalOfTyped(Event $event, array $attendees, bool $buyerAttends, int $guestCount = 0, ?EventWaitlistEntry $offer = null, bool $walkIn = false, ?string $email = null): ?Refusal
    {
        $meetings = $this->events->meetingsOf([$event])[$event->id] ?? [];
        $refusal = $this->open($event, $meetings, $walkIn) ?? $this->emailRefusal($email);
        if ($refusal !== null) {
            return $refusal;
        }
        if (! $walkIn && $this->events->rulesOf($event)->whoCanCome->audience === EventAudience::Members && $attendees !== []) {
            $audience = (new EventsForMembers)->audience();

            return new Refusal(RefusalCode::AudienceExcludes, "This event is for {$audience->key->words()}. A membership in good standing opens it.", "Nobody typed is in the set {$audience->key->value}.", [$attendees[0]->field => 'Not in the audience.'], audience: $audience);
        }
        $lines = $this->events->rulesOf($event)->whoCanCome->ageLines;
        foreach ($attendees as $attendee) {
            $typed = $attendee->asTyped();
            $from = $this->bandStart($typed, $meetings);
            $line = $lines->lineFor($from ?? -1);
            $refusal = $this->ageRefusal($lines, $line, $from !== null, $typed, $attendee->isBuyer, ! $attendee->isBuyer && $buyerAttends, [$attendee->field => self::why($line)], $meetings);
            if ($refusal !== null) {
                return $refusal;
            }
        }
        $required = $walkIn || $event->course_id === null || $attendees === [] ? [] : ($this->certifications->requiredOf([$event->course_id])[$event->course_id] ?? []);
        if ($required !== []) {
            // Nobody typed is on record, so nobody typed holds a certification.
            return self::certificationRequired($required, $attendees[0]->isBuyer ? null : $attendees[0]->name, [$attendees[0]->field => self::lacks($required)]);
        }
        $refusal = $walkIn || $attendees === [] ? null : $this->refresherRefusal($event, null, $attendees[0]->isBuyer ? null : $attendees[0]->name, [$attendees[0]->field => 'Does not hold the certification this refreshes.']);
        if ($refusal !== null) {
            return $refusal;
        }
        $refusal = $this->guestsRefusal($event, $guestCount);
        if ($refusal !== null) {
            return $refusal;
        }

        return $walkIn ? null : $this->full($event, count($attendees) + $guestCount, $offer);
    }

    /**
     * Whether each of some people holds what a class's course requires before registering, current or due
     * for renewal (CERT-5, CERT-6), or has it on its way by a seat in an earlier class that grants it, and,
     * at a class of a refresher course, each certification it refreshes in a state that can still be
     * renewed (CERT-7), each judged by their own holdings and registrations alone: asked among the checks of
     * registering, under the event's lock, and again of a purchase of seats before it is paid or completed.
     *
     * @param  Event  $event  The event; a general event requires nothing.
     * @param  array<int, ?Person>  $people  Who would hold a seat, by their place; null for one typed, who holds none.
     * @param  ?Person  $registrar  Who registers them; null for a buyer typed.
     * @param  bool  $lock  Whether the earlier registrations that give a certification on its way are taken for share, as they are where a seat is given; false for a read.
     * @param  ?RegistrationCheckReads  $reads  What is read for a page of events the event is among; null to read it for this event alone.
     * @return ?Refusal `certificationRequired` naming the first person who lacks one, and what they lack.
     */
    public function certificationsRefusal(Event $event, array $people, ?Person $registrar, bool $lock, ?RegistrationCheckReads $reads = null): ?Refusal
    {
        if ($event->course_id === null) {
            return null;
        }
        $reads = self::readsOf($event, $reads);
        foreach ($people as $place => $person) {
            if ($person !== null && ! isset($reads->missing[$person->id])) {
                $found = $this->onItsWay->missingAndLateForEachOf($reads->events, [$person], $lock);
                $reads->missing[$person->id] = $found['missing'][$person->id];
                $reads->late[$person->id] = $found['late'][$person->id] ?? [];
            }
            $missing = $person === null
                ? ($this->certifications->requiredOf([$event->course_id])[$event->course_id] ?? [])
                : $reads->missing[$person->id][$event->id];
            if ($missing !== []) {
                $name = $person === null || $person->id === $registrar?->id ? null : $person->display_name;
                $late = $person === null ? '' : $this->lateWords($reads->late[$person->id][$event->id] ?? [], $name !== null);

                return self::certificationRequired($missing, $name, self::field($place, self::lacks($missing).$late), $late);
            }
            $refusal = $this->refresherRefusal($event, $person, $person === null || $person->id === $registrar?->id ? null : $person->display_name, self::field($place, 'Does not hold the certification this refreshes.'), $reads);
            if ($refusal !== null) {
                return $refusal;
            }
        }

        return null;
    }

    /**
     * Whether people register for an event here and registration is open now: the first of the checks,
     * asked again of a purchase of seats before it is paid or completed.
     *
     * @param  Event  $event  The event.
     * @param  bool  $walkIn  Whether an event walk-in code lets the person in, so registration that has closed and an event that has started or ended are lifted.
     * @return ?Refusal `registrationNotHere`, `eventCanceled`, `eventEnded` or `registrationClosed`.
     */
    public function openRefusal(Event $event, bool $walkIn = false): ?Refusal
    {
        return $this->open($event, $this->events->meetingsOf([$event])[$event->id] ?? [], $walkIn);
    }

    /**
     * The checks of joining an event's waitlist, as registering asks them (EVT-31): the event, the
     * audience, what a class's course requires of the one who would hold the seat, and a person registered
     * already; then `eventNotFull` where the event has no limit or the
     * seats asked are still free.
     *
     * @param  Event  $event  The event, locked.
     * @param  ?Person  $person  Who joins; null for a caller nobody signed in.
     * @param  int  $quantity  The seats wanted.
     * @param  ?string  $email  The email a caller nobody signed in typed; null for a person.
     * @param  ?PricingLevelDetails  $level  The level waited for, whose list it is, where the event waits by level; null for the event's one list. Its seats left, not the event's, decide `eventNotFull`.
     * @return ?Refusal `registrationNotHere`, `eventCanceled`, `eventEnded`, `registrationClosed`,
     *                  `registrationBlocked` for a person signed in, `emailRefused` for an address typed,
     *                  `audienceExcludes`, `certificationRequired`, `alreadyRegistered` or `eventNotFull`.
     */
    public function joinRefusal(Event $event, ?Person $person, int $quantity, ?string $email = null, ?PricingLevelDetails $level = null): ?Refusal
    {
        $refusal = $this->openRefusal($event) ?? ($person === null ? $this->emailRefusal($email) : $this->blockedRefusal([$person], $person, false, false));
        if ($refusal !== null) {
            return $refusal;
        }
        if ($person === null && $this->events->rulesOf($event)->whoCanCome->audience === EventAudience::Members) {
            $audience = (new EventsForMembers)->audience();

            return new Refusal(RefusalCode::AudienceExcludes, "This event is for {$audience->key->words()}. A membership in good standing opens it.", "A caller nobody signed in is not in the set {$audience->key->value}.", [], audience: $audience);
        }
        if ($person !== null) {
            $refusal = $this->audience($event, $person, $person, 0, new RegistrationCheckReads([$event]));
            if ($refusal !== null) {
                return $refusal;
            }
        }
        // Who could not register may not wait for a seat either (CERT-5); a caller nobody signed in holds none.
        if ($event->course_id !== null) {
            $late = '';
            if ($person === null) {
                $missing = $this->certifications->requiredOf([$event->course_id])[$event->course_id] ?? [];
            } else {
                $found = $this->onItsWay->missingAndLateForEachOf([$event], [$person]);
                $missing = $found['missing'][$person->id][$event->id];
                $late = $this->lateWords($found['late'][$person->id][$event->id] ?? [], false);
            }
            if ($missing !== []) {
                return self::certificationRequired($missing, null, [], $late);
            }
            $refusal = $this->refresherRefusal($event, $person, null, []);
            if ($refusal !== null) {
                return $refusal;
            }
        }
        if ($person !== null) {
            if ($this->registrations->liveOfPeople($event->id, [$person->id]) !== []) {
                return new Refusal(RefusalCode::AlreadyRegistered, 'You are registered for this event already.', 'The person holds a registration for the event that was not canceled.');
            }
        }
        if ($level !== null) {
            $left = EventSeats::levelLeft($level, $this->seats->ofLevels([$event->id])[$event->id] ?? []);
            if ($left === null || $left >= $quantity) {
                return new Refusal(RefusalCode::EventNotFull, 'That option has seats left. Register instead.', 'The pricing level has no number, or the seats asked of it are free.');
            }

            return null;
        }
        if ($this->events->rulesOf($event)->seats === null || $this->full($event, $quantity) === null) {
            return new Refusal(RefusalCode::EventNotFull, 'There are seats left. Register instead.', 'The event has no limit, or the seats asked are free.');
        }

        return null;
    }

    /**
     * What an event asks to be signed, as {@see askedOfEach()} decides it.
     *
     * @param  Event  $event  The event.
     * @return list<array{document: Document, version: DocumentVersion}> In that order.
     */
    public function askedOf(Event $event): array
    {
        return $this->askedOfEach([$event])[$event->id];
    }

    /**
     * What each of some events asks to be signed (docs/design.md ACC-30, CNT-7, AGR-4, AGR-5), as
     * {@see EventAgreements::ofEach()} alone decides it: for a class, and a general event whose on/off is on, the
     * agreements required for classes and events, then those its place requires (its area's and each area's
     * above, nearest first; held elsewhere or with no place yet, what the areas at the top list), none of either
     * held online; then each document a class's course carries that must be signed and is not retired, in the
     * course's order; each document once, with the version
     * it stands at. Who is current in each is the one rule of the agreements part, a person under 18's two parts
     * included. Read in a fixed number of statements however many events and documents.
     *
     * @param  list<Event>  $events  The events.
     * @return array<int, list<array{document: Document, version: DocumentVersion}>> By the events' row keys, each in that order.
     */
    public function askedOfEach(array $events): array
    {
        return $this->asked->ofEach($events);
    }

    /**
     * Of what an event asks to be signed, what is asked of a person ({@see AskedAgreements}) and they are not
     * current in now, in the same order: their signatures of every one read in two statements. A person not on
     * record is asked only what is for everyone, and has signed none of it.
     *
     * @param  list<array{document: Document, version: DocumentVersion}>  $asked  What the event asks, as {@see askedOf()} gives it.
     * @param  ?Person  $person  The person; null for one not on record.
     * @return list<array{document: Document, version: DocumentVersion}>
     */
    public function notCurrentIn(array $asked, ?Person $person): array
    {
        if ($asked === []) {
            return [];
        }
        $now = $this->days->now();
        $theirs = $this->askedOfPeople->of($person, array_map(static fn (array $one): Document => $one['document'], $asked), $now);
        $current = $theirs === [] ? [] : ($person === null ? array_fill_keys(array_map(static fn (Document $document): int => $document->id, $theirs), false) : $this->signatures->currentIn($person, $theirs, $now));

        return array_values(array_filter($asked, static fn (array $one): bool => isset($current[$one['document']->id]) && ! $current[$one['document']->id]));
    }

    /**
     * Whether a person is current in everything an event asks to be signed now, so a check-in of theirs
     * waits on nothing: true where the event asks nothing.
     *
     * @param  Event  $event  The event.
     * @param  Person  $person  The person.
     */
    public function signedAll(Event $event, Person $person): bool
    {
        return $this->notCurrentIn($this->askedOf($event), $person) === [];
    }

    /**
     * What a person has still to sign for an event (docs/design.md R574, AGR-4, AGR-5, CNT-7): each document the
     * event asks that is asked of them and they are not current in now, as {@see askedOf()} orders them, by its id, the number of
     * the version it stands at, the one signed, and that version's title; empty where nothing is left. It holds no registration back,
     * and a signature counts for every event while it is current (AGR-3), so once signed nothing is named for
     * any event.
     *
     * @param  Event  $event  The event.
     * @param  Person  $person  The person.
     * @return list<array{documentId: string, versionNumber: int, title: string}>
     */
    public function toSign(Event $event, Person $person): array
    {
        return $this->toSignOfEach([$event], $person)[$event->id];
    }

    /**
     * What a person has still to sign for each of some events, as {@see toSign()} gives it for one: what
     * they all ask read once ({@see askedOfEach()}), and the person's signatures of every document among them
     * in two statements more, however many events.
     *
     * @param  list<Event>  $events  The events.
     * @param  Person  $person  The person.
     * @return array<int, list<array{documentId: string, versionNumber: int, title: string}>> By the events' row keys.
     */
    public function toSignOfEach(array $events, Person $person): array
    {
        $asked = $this->askedOfEach($events);
        $all = [];
        foreach ($asked as $documents) {
            foreach ($documents as $one) {
                $all[$one['document']->id] = $one['document'];
            }
        }
        $now = $this->days->now();
        $theirs = $all === [] ? [] : $this->askedOfPeople->of($person, array_values($all), $now);
        $current = $theirs === [] ? [] : $this->signatures->currentIn($person, $theirs, $now);
        $toSign = [];
        foreach ($asked as $eventKey => $documents) {
            $left = array_values(array_filter($documents, static fn (array $one): bool => isset($current[$one['document']->id]) && ! $current[$one['document']->id]));
            $toSign[$eventKey] = array_map(static fn (array $one): array => ['documentId' => $one['document']->public_id, 'versionNumber' => $one['version']->number, 'title' => $one['version']->title], $left);
        }

        return $toSign;
    }

    /**
     * What an event asks to be signed, for each of some people, read for them all in the one reading of their
     * signatures, whatever the number of people and documents: each document it asks that is asked of each
     * ({@see AskedAgreements::ofEach()}) and each is not current in, in its order ({@see askedOf()}), with who still signs it, as the roster and the check-in give it.
     *
     * @param  Event  $event  The event.
     * @param  list<Person>  $people  The people.
     * @return array<int, list<CheckInToSign>> By the people's row keys; a person with nothing left is not in it.
     */
    public function toSignOfPeople(Event $event, array $people): array
    {
        if ($people === []) {
            return [];
        }
        $documents = $this->askedOf($event);
        if ($documents === []) {
            return [];
        }
        $askedOfEach = $this->askedOfPeople->ofEach($people, array_map(static fn (array $one): Document => $one['document'], $documents));
        $asked = [];
        $of = [];
        foreach ($people as $person) {
            foreach ($documents as $place => $one) {
                if (! $askedOfEach[$person->id][$one['document']->id]) {
                    continue;
                }
                $of[] = [$person->id, $place];
                $asked[] = [$person, $one['document']];
            }
        }
        $parts = $this->signatures->partsOfEach($asked, $this->days->now());
        $toSign = [];
        foreach ($of as $key => [$personKey, $place]) {
            $one = $documents[$place];
            if ($parts[$key]['stillToSign'] !== []) {
                $toSign[$personKey][] = new CheckInToSign($one['document']->publicId(), $one['version']->title, $parts[$key]['stillToSign'], $parts[$key]['signers']);
            }
        }

        return $toSign;
    }

    /**
     * The pricing level each person's seat is of, as the call chose them (docs/design.md EVT-43): the one
     * named for each, or, where none is named and the event offers one level, that one. A level that is not
     * one of the event's, or is retired, is refused, and so is a seat with none named where the event offers
     * several. Where the numbers are asked, as they are under the event's lock as a seat is given, each
     * level chosen with a number must still take its seats, the first person's guests at that person's
     * level, counted as seats are ({@see SeatsTaken::ofLevels()}).
     *
     * @param  Event  $event  The event, locked where the numbers are relied on.
     * @param  list<?string>  $ids  The level named for each person, in the order the people are given; null where none was named.
     * @param  int  $guestCount  How many guests come with the first person, at their level.
     * @param  string  $field  The field a refusal names.
     * @param  bool  $list  Whether the field is a list, which each person's place is added to; false for one level's alone.
     * @param  bool  $counted  Whether the numbers are asked; false for a price quote, which gives no seat.
     * @param  ?EventWaitlistEntry  $offer  The place whose offered seat is taken, of a level's list; its level's seats are then counted without the waitlist's, less the other places' live offers, and never more than it asks (EVT-31). Null for none.
     * @return list<PricingLevelDetails>|Refusal In the order of the people. A refusal: `invalidArgument` for a
     *                                           person with no level named where the event offers several;
     *                                           `unknownReference` for a level not the event's or retired;
     *                                           `pricingLevelSoldOut` for a level whose number is reached.
     */
    public function chosenLevels(Event $event, array $ids, int $guestCount, string $field, bool $list = true, bool $counted = true, ?EventWaitlistEntry $offer = null): array|Refusal
    {
        $rules = $this->events->rulesOf($event);
        $named = static fn (int $place): string => $list ? "{$field}.{$place}" : $field;
        $offered = $offer?->pricing_level_id === null ? null : $rules->levelOfKey($offer->pricing_level_id);
        $chosen = [];
        foreach ($ids as $place => $id) {
            // A seat offered of a level's list is taken at that level (EVT-31).
            $id ??= $offered?->id;
            if ($offered !== null && $id !== $offered->id) {
                return StandardRefusals::invalidArgument([$named($place) => 'The seat offered is for '.($offered->name ?? 'its option').'.'], 'A seat offered of a pricing level\'s list is taken at that level.');
            }
            if ($id === null) {
                if ($rules->several()) {
                    return StandardRefusals::invalidArgument([$named($place) => 'Choose an option for each person.'], 'The event offers several pricing levels, and none was named for a seat.');
                }
                $chosen[] = $rules->first();

                continue;
            }
            $level = $rules->level($id);
            if ($level === null || $level->retired) {
                return new Refusal(RefusalCode::UnknownReference, 'That option is not offered any more. Choose another.', 'The pricing level named is not one the event offers.', [$named($place) => 'Not an option of this event.']);
            }
            $chosen[] = $level;
        }
        if (! $counted || array_filter($chosen, static fn (PricingLevelDetails $level): bool => $level->limit !== null) === []) {
            return $chosen;
        }
        $asked = [];
        foreach ($chosen as $place => $level) {
            $asked[$level->key] = ($asked[$level->key] ?? 0) + 1 + ($place === 0 ? $guestCount : 0);
        }
        $taken = $this->seats->ofLevels([$event->id], $offered === null ? [] : [self::WAITLIST_SEATS])[$event->id] ?? [];
        foreach ($chosen as $place => $level) {
            $left = EventSeats::levelLeft($level, $taken);
            if ($offered !== null && $left !== null) {
                $left = min($offer->quantity, $left - $this->waitlist->offeredSeats($event, $offer, $offered->key));
            }
            if ($left !== null && $left < $asked[$level->key]) {
                $words = $left <= 0 ? 'That option is sold out. Choose another.' : ($left === 1 ? 'Only one of that option is left, too few for everyone in this registration.' : "Only {$left} of that option are left, too few for everyone in this registration.");

                return new Refusal(RefusalCode::PricingLevelSoldOut, $words, "Seats left of the level: {$left}; asked: {$asked[$level->key]}.", [$named($place) => $words]);
            }
        }

        return $chosen;
    }

    /**
     * Whether a person is priced as a member now: in good standing or in grace (EVT-2, EVT-3).
     *
     * @param  Person  $person  The person.
     */
    public function priceFor(Person $person): EventPriceFor
    {
        return $this->sets->contains((new EventsForMembers)->audience(), $person, $this->days->now()) ? EventPriceFor::Member : EventPriceFor::Nonmember;
    }

    /**
     * What one seat is billed, the one rule of every way of registering (EVT-3, EVT-5, EVT-43): of the
     * pricing level the seat is of, the member's price for a person priced as a member, and otherwise the
     * nonmember's, or the member's where the level has none; and the level's materials fee beside it where
     * it is more than nothing; each in the tax class the level sets it apart in (PAY-67), and each line
     * naming the level where the event offers several.
     *
     * @param  EventRuleSet  $rules  The event's rules as they stand.
     * @param  PricingLevelDetails  $level  The level, one of the rules' own, as they price it.
     * @param  EventPriceFor  $for  Which price the person pays.
     */
    public static function seatCharge(EventRuleSet $rules, PricingLevelDetails $level, EventPriceFor $for): SeatCharge
    {
        $fee = $level->materialsFee;

        return new SeatCharge(
            $level->seatPrice($for),
            $fee !== null && $fee->amount > 0 ? $fee : null,
            $level->seatTaxClassKey,
            $level->materialsFeeTaxClassKey,
            $rules->several() ? $level->name : null,
        );
    }

    /**
     * Read ahead, for some people at once, what the checks would otherwise read person by person when
     * each is asked alone with the same reads (EVT-12, `yours.others`): the block that holds for each, the
     * events each holds a registration for, each one's guardians on record, and what is on record of the
     * age of each who has no date of birth; at an event for members,
     * whether each is a member now, by the standing the set of members reads; and at a class, what its
     * course requires that each neither holds nor has on its way, and what each holds that it refreshes; so
     * asking the checks of each costs the same statements however many people there are.
     *
     * @param  list<Person>  $people  The people.
     * @param  RegistrationCheckReads  $reads  The reads the checks are then asked with.
     */
    public function readAhead(array $people, RegistrationCheckReads $reads): void
    {
        if ($people === []) {
            return;
        }
        $keys = array_map(static fn (Person $person): int => $person->id, $people);
        $holding = $this->blocks->getActiveAt($keys, $this->days->now());
        $held = $this->registrations->liveEventKeysOfEach($keys, $reads->eventKeys());
        $guardians = $this->guardians->getGuardiansByPerson($people);
        $reads->ages += $this->minors->getAgesOnRecordByPerson(array_values(array_filter($people, static fn (Person $person): bool => $person->date_of_birth === null)));
        $this->readSuspended($people, $reads);
        foreach ($keys as $key) {
            $reads->blocks[$key] = $holding[$key] ?? null;
            $reads->live[$key] = array_fill_keys($held[$key] ?? [], true);
            $reads->guardians[$key] = $guardians[$key] ?? [];
        }
        if (array_filter($reads->events, fn (Event $event): bool => $this->rulesIn($reads, $event)->whoCanCome->audience === EventAudience::Members) !== []) {
            // The set of members holds whoever stands as a member, so each one's standing is read at once.
            $statuses = $this->statuses->getPersonStatusesAt($people, $this->days->now());
            foreach ($keys as $key) {
                $reads->members[$key] = $statuses[$key]->isEventMember();
            }
        }
        $classes = array_values(array_filter($reads->events, static fn (Event $event): bool => $event->course_id !== null));
        if ($classes === []) {
            return;
        }
        $found = $this->onItsWay->missingAndLateForEachOf($reads->events, $people);
        $reads->missing += $found['missing'];
        foreach ($keys as $key) {
            $reads->late[$key] ??= $found['late'][$key] ?? [];
        }
        $reads->refreshed ??= self::refreshedBy(array_values(array_unique(array_map(static fn (Event $event): int => (int) $event->course_id, $classes))));
        $refreshed = array_map(static fn (Certification $certification): int => $certification->id, array_merge([], ...array_values($reads->refreshed)));
        if ($refreshed !== []) {
            $records = $this->holdings->recordsOf($keys, $refreshed);
            $now = $this->days->now();
            foreach ($keys as $key) {
                $reads->renewable[$key] = $this->holdings->renewableAt($records[$key] ?? [], $now);
            }
        }
    }

    /**
     * The refusal of the first of some people a block from registering holds for now (EVT-21), the blocks
     * read in one statement for them all.
     *
     * @param  list<Person>  $people  Who would hold a seat, the person the call names first.
     * @param  ?Person  $registrar  Who registers them; null for an integration key.
     * @param  bool  $byAdmin  Whether an admin registers them, who is told to end the block first.
     * @param  bool  $named  Whether the refusal names the person's field; false where the call has none.
     * @param  ?RegistrationCheckReads  $reads  The reads of the call, which keep each person's block once read; null to read them here.
     * @return ?Refusal `registrationBlocked`, carrying when the block ends.
     */
    private function blockedRefusal(array $people, ?Person $registrar, bool $byAdmin, bool $named = true, ?RegistrationCheckReads $reads = null): ?Refusal
    {
        $reads ??= new RegistrationCheckReads([]);
        $unread = array_values(array_filter(array_map(static fn (Person $person): int => $person->id, $people), static fn (int $key): bool => ! array_key_exists($key, $reads->blocks)));
        if ($unread !== []) {
            $holding = $this->blocks->getActiveAt($unread, $this->days->now());
            foreach ($unread as $key) {
                $reads->blocks[$key] = $holding[$key] ?? null;
            }
        }
        foreach ($people as $place => $person) {
            $block = $reads->blocks[$person->id] ?? null;
            if ($block === null) {
                continue;
            }
            $endsAt = $block->ends_at?->toDateTimeImmutable() ?? throw new \LogicException('An approved block has an end.');
            $day = $this->eventDays->local($endsAt)->format('l, F j');
            $message = match (true) {
                $byAdmin => "{$person->display_name} can't register for classes until {$day}. End their block first, then register them.",
                $person->id === $registrar?->id => "You can't register for classes until {$day}.",
                default => "{$person->display_name} can't register for classes until {$day}.",
            };

            return new Refusal(RefusalCode::RegistrationBlocked, $message, 'An approved block from registering holds for the person; blockedUntil is when it ends.', $named ? self::field($place, 'Blocked from registering.') : [], blockedUntil: $endsAt);
        }

        return null;
    }

    /**
     * The refusal of the first of some people who is suspended now (MEM-10): in words that say they cannot
     * register and until when, where the suspension has an end, and never why; an admin is told to lift it.
     * Another person registering them is answered as a block is answered, `registrationBlocked`, so nothing
     * says it is a suspension; the person themselves and an admin are answered `notInGoodStanding`.
     *
     * @param  list<Person>  $people  Who would hold a seat, the person the call names first.
     * @param  ?Person  $registrar  Who registers them; null for an integration key.
     * @param  bool  $byAdmin  Whether an admin registers them.
     * @param  RegistrationCheckReads  $reads  The reads of the call, which keep who is suspended once read.
     * @return ?Refusal `notInGoodStanding` to the person and an admin, `registrationBlocked` to anyone else, naming the person's field.
     */
    private function suspendedRefusal(array $people, ?Person $registrar, bool $byAdmin, RegistrationCheckReads $reads): ?Refusal
    {
        $this->readSuspended($people, $reads);
        foreach ($people as $place => $person) {
            $suspended = array_key_exists($person->id, $reads->suspended) ? $reads->suspended[$person->id] : false;
            if ($suspended === false) {
                continue;
            }
            $until = $suspended === null ? '' : ' until '.$this->eventDays->local($suspended)->format('l, F j');
            if ($byAdmin || $person->id === $registrar?->id) {
                $message = $byAdmin ? "{$person->display_name} is suspended. Lift the suspension first, then register them." : "You can't register for classes{$until}.";

                return new Refusal(RefusalCode::NotInGoodStanding, $message, 'A suspension of the person holds now (MEM-10).', self::field($place, 'Can\'t register now.'));
            }

            // To anyone else, as a block is answered: that they cannot register and until when, never why.
            return new Refusal(RefusalCode::RegistrationBlocked, "{$person->display_name} can't register for classes{$until}.", 'The person cannot register now; blockedUntil is when that ends, where it has an end.', self::field($place, 'Can\'t register now.'), blockedUntil: $suspended);
        }

        return null;
    }

    /**
     * Read, for those of some people not read yet, whether each is suspended now and until when, in one
     * statement for them all and one more for each who is.
     *
     * @param  list<Person>  $people  The people.
     * @param  RegistrationCheckReads  $reads  Where it is kept.
     */
    private function readSuspended(array $people, RegistrationCheckReads $reads): void
    {
        $unread = array_values(array_filter($people, static fn (Person $person): bool => ! array_key_exists($person->id, $reads->suspended)));
        if ($unread === []) {
            return;
        }
        $suspended = array_fill_keys($this->suspensions->listSuspendedAt(array_map(static fn (Person $person): int => $person->id, $unread), $this->days->now()), true);
        foreach ($unread as $person) {
            $reads->suspended[$person->id] = isset($suspended[$person->id]) ? $this->suspensions->findCurrent($person)?->ends_at?->toDateTimeImmutable() : false;
        }
    }

    /**
     * The refusal of an email a caller nobody signed in typed, where it is on file for a person a block
     * from registering holds for now (EVT-4, EVT-21): in words that give no reason and name nobody.
     *
     * @param  ?string  $email  The address typed; null for none.
     * @return ?Refusal `emailRefused`, naming `email`.
     */
    private function emailRefusal(?string $email): ?Refusal
    {
        if ($email === null || ! $this->addressBlocked($email)) {
            return null;
        }
        $words = 'We can\'t register this address online. Please contact us.';

        return new Refusal(RefusalCode::EmailRefused, $words, $words, ['email' => $words]);
    }

    /**
     * Whether an email typed is on file for a person a block from registering holds for now (EVT-21): the
     * same statements run whatever is on file, for nobody, for a person blocked or not, or for one brought
     * from the old system, so how long it takes tells nothing (SEC-16, D214).
     *
     * @param  string  $email  The address typed.
     */
    private function addressBlocked(string $email): bool
    {
        $records = $this->onFile->listByEmail($email);

        return $this->blocks->getActiveAt(array_map(static fn (Person $person): int => $person->id, $records), $this->days->now()) !== [];
    }

    /**
     * Whether people register for the event here and registration is open now: with a walk-in code, an
     * event that has ended and registration that has closed are not asked.
     *
     * @param  Event  $event  The event.
     * @param  list<EventMeeting>  $meetings  Its meetings, the first first.
     * @param  bool  $walkIn  Whether an event walk-in code lets the person in.
     */
    private function open(Event $event, array $meetings, bool $walkIn): ?Refusal
    {
        if ($event->state() === EventState::Canceled) {
            return new Refusal(RefusalCode::EventCanceled, 'This event was canceled, so nobody can register for it.', 'The event was canceled.');
        }
        if ($event->state() === EventState::Private) {
            return new Refusal(RefusalCode::RegistrationNotHere, 'Nobody registers for a private booking.', 'The event is private.');
        }
        if ($event->state() === EventState::Draft) {
            return new Refusal(RefusalCode::RegistrationClosed, 'Registration opens once the event is published.', 'The event is a draft.');
        }
        if ($event->registration !== EventRegistration::Here) {
            return new Refusal(RefusalCode::RegistrationNotHere, 'Nobody registers for this event. Just come.', "The event's registration is {$event->registration->value}.");
        }
        if ($walkIn) {
            return null;
        }
        if ($this->events->isOver($meetings)) {
            return EventRepository::ended();
        }
        $closesAt = $this->terms->termsOf($event, $meetings)->closesAt;
        if ($closesAt === null || $this->days->now() >= $closesAt) {
            return self::closed();
        }

        return null;
    }

    /**
     * The refusal of registering once registration has closed: the one sentence, which the practice class's
     * answer of what it is to its instructor says too (docs/design.md EVT-48).
     */
    public static function closed(): Refusal
    {
        return new Refusal(RefusalCode::RegistrationClosed, 'Registration for this event has closed.', 'Registration closes when the first meeting starts.');
    }

    /**
     * Whether a person is in the audience of an event for members.
     *
     * @param  Event  $event  The event.
     * @param  Person  $person  The person.
     * @param  ?Person  $registrar  Who registers them; null for an integration key.
     * @param  int  $place  The person's place among those registered together.
     * @param  RegistrationCheckReads  $reads  The reads of the call, which keep whether the person is a member once asked.
     */
    private function audience(Event $event, Person $person, ?Person $registrar, int $place, RegistrationCheckReads $reads): ?Refusal
    {
        if ($this->rulesIn($reads, $event)->whoCanCome->audience !== EventAudience::Members || ($reads->members[$person->id] ??= $this->priceFor($person) === EventPriceFor::Member)) {
            return null;
        }
        $audience = (new EventsForMembers)->audience();
        $who = $person->id === $registrar?->id ? 'you are not' : "{$person->display_name} is not";

        return new Refusal(RefusalCode::AudienceExcludes, "This event is for {$audience->key->words()}, and {$who} one now. A membership in good standing opens it.", "The person is not in the set {$audience->key->value}.", self::field($place, 'Not in the audience.'), audience: $audience);
    }

    /**
     * Whether a person's age line lets them come: alone, with a guardian registered in the same call, or
     * not at all; a person whose band is not known is refused where the event asks an age.
     *
     * @param  AgeLines  $lines  The event's age lines.
     * @param  ?int  $from  The age the person's band starts at on the day of the first meeting ({@see bandStart()}); null for a band not known.
     * @param  Person  $person  The person.
     * @param  ?Person  $registrar  Who registers them; null for an integration key.
     * @param  list<Person>  $people  Everyone registered together.
     * @param  int  $place  The person's place among them.
     * @param  list<EventMeeting>  $meetings  The event's meetings, the first first.
     * @param  RegistrationCheckReads  $reads  The reads of the call, which keep each person's guardians once read.
     */
    private function ageLine(AgeLines $lines, ?int $from, Person $person, ?Person $registrar, array $people, int $place, array $meetings, RegistrationCheckReads $reads): ?Refusal
    {
        $line = $lines->lineFor($from ?? -1);
        $guardianComes = false;
        if ($line === AgeLine::WithGuardian) {
            $together = array_map(static fn (Person $other): int => $other->id, $people);
            if (! array_key_exists($person->id, $reads->guardians)) {
                $reads->guardians[$person->id] = $this->guardians->getGuardians($person);
            }
            foreach ($reads->guardians[$person->id] as $guardian) {
                $guardianComes = $guardianComes || ($guardian->id !== $person->id && in_array($guardian->id, $together, true));
            }
        }

        return $this->ageRefusal($lines, $line, $from !== null, $person, $person->id === $registrar?->id, $guardianComes, self::field($place, self::why($line)), $meetings);
    }

    /**
     * The refusal of a person's age line, where it refuses: a band not known where the event asks an age;
     * a line that does not let them come; a line that asks a guardian, where none comes with them.
     *
     * @param  AgeLines  $lines  The event's age lines.
     * @param  AgeLine  $line  The line of the person's band on the day of the first meeting, or the line of an unknown age.
     * @param  bool  $known  Whether the person's band is known ({@see bandStart()}).
     * @param  Person  $person  The person, on record or as typed.
     * @param  bool  $self  Whether the person is the one who registers.
     * @param  bool  $guardianComes  Whether a guardian of theirs is registered in the same call.
     * @param  array<string, string>  $field  The field the refusal names.
     * @param  list<EventMeeting>  $meetings  The event's meetings, the first first.
     */
    private function ageRefusal(AgeLines $lines, AgeLine $line, bool $known, Person $person, bool $self, bool $guardianComes, array $field, array $meetings): ?Refusal
    {
        if (! $known) {
            if ($this->everyBandAlone($lines)) {
                return null;
            }

            return new Refusal(RefusalCode::AgeLineExcludes, $self
                ? 'This event depends on age, and your date of birth is not on record. Add it to your profile, then register.'
                : "This event depends on age, and the date of birth of {$person->display_name} is not on record. Add it to their profile, then register them.", 'The person has no date of birth, an age saved in its place, or the band a plan added them as, says they are under 18, and the event has a line that is not alone.', array_map(static fn (string $why): string => 'No date of birth on record.', $field));
        }
        if ($line === AgeLine::NotAtAll) {
            return new Refusal(RefusalCode::AgeLineExcludes, $self
                ? 'This event is not open to people of your age on the day it starts.'
                : "This event is not open to people of the age {$person->display_name} will be on the day it starts.", 'The age line of the band is notAtAll.', $field);
        }
        if ($line === AgeLine::WithGuardian && ! $guardianComes) {
            return new Refusal(RefusalCode::GuardianNeeded, $self
                ? 'At your age this event is attended with a guardian. Your guardian registers you together with themselves.'
                : "At the age of {$person->display_name} this event is attended with a guardian, who registers them together with themselves.", 'The age line of the band is withGuardian, and no guardian on record is registered in the same call.', $field);
        }

        return null;
    }

    /**
     * The refusal of a seat to a person who lacks what a class's course requires.
     *
     * @param  non-empty-list<Certification>  $missing  What they lack, by name.
     * @param  ?string  $name  The person's name where another registers them; null for the one who registers.
     * @param  array<string, string>  $field  The field the refusal names.
     * @param  string  $late  What is said of a seat of theirs in a class that grants it but meets too late, with its leading space; empty for none.
     */
    private static function certificationRequired(array $missing, ?string $name, array $field, string $late = ''): Refusal
    {
        $names = self::names($missing);
        $required = count($missing) === 1 ? "{$names} is required before registering for this class" : "{$names} are required before registering for this class";
        $message = ($name === null ? "{$required}." : "{$required}, and {$name} does not hold ".(count($missing) === 1 ? 'it.' : 'them.')).$late;

        return new Refusal(
            RefusalCode::CertificationRequired,
            $message,
            'The class\'s course requires certifications the person does not hold, current or due for renewal; certifications names them.',
            $field,
            certifications: array_map(static fn (Certification $certification): array => ['id' => $certification->public_id, 'name' => $certification->name], $missing),
        );
    }

    /**
     * The refusal of a seat at a class of a refresher course to a person who does not hold a certification
     * it refreshes in a state that can still be renewed now (CERT-7): current, due for renewal, or expired
     * and not yet lapsed, as {@see CertificationHoldings::renewableAt()} judges it. A lapsed or revoked
     * holding, or none, does not count, so that person takes the course that grants it. A certification
     * counts as refreshed by the course as its grant on completion reads it: one that names the course as
     * its refresher, is renewed by it, and is not deleted. The one check of it, asked wherever what a
     * class's course requires is asked.
     *
     * @param  Event  $event  The event; a general event refreshes nothing.
     * @param  ?Person  $person  Who would hold the seat; null for one typed or not signed in, who holds none.
     * @param  ?string  $name  The person's name where another registers them; null for the one who registers.
     * @param  array<string, string>  $field  The field the refusal names.
     * @param  ?RegistrationCheckReads  $reads  The reads of the call, which keep what the courses of its events refresh and what the person holds of it; null to read it for this event alone.
     * @return ?Refusal `certificationRequired` naming the first certification not held, by name.
     */
    private function refresherRefusal(Event $event, ?Person $person, ?string $name, array $field, ?RegistrationCheckReads $reads = null): ?Refusal
    {
        if ($event->course_id === null) {
            return null;
        }
        $reads = self::readsOf($event, $reads);
        $reads->refreshed ??= self::refreshedBy(array_values(array_unique(array_filter(array_map(static fn (Event $one): ?int => $one->course_id, $reads->events)))));
        $refreshed = $reads->refreshed[$event->course_id] ?? [];
        if ($refreshed === []) {
            return null;
        }
        // Whether a holding can still be renewed is judged of each certification alone, so what the person
        // holds of everything the courses of the reads refresh is read once.
        $held = $person === null ? [] : ($reads->renewable[$person->id] ??= $this->holdings->renewableAt($this->holdings->recordsOf([$person->id], array_map(static fn (Certification $certification): int => $certification->id, array_merge([], ...array_values($reads->refreshed))))[$person->id] ?? [], $this->days->now()));
        foreach ($refreshed as $certification) {
            if (in_array($certification->id, $held, true)) {
                continue;
            }
            $granting = $certification->course_id === null ? null : $certification->course;
            $only = "Only people who hold {$certification->name} can take its refresher";
            $message = $name === null
                ? "{$only}.".($granting === null ? '' : " Take {$granting->name} instead.")
                : "{$only}, and {$name} does not hold it.".($granting === null ? '' : " Register them for {$granting->name} instead.");

            return new Refusal(
                RefusalCode::CertificationRequired,
                $message,
                'The class\'s course refreshes a certification the person does not hold in a state that can still be renewed; certifications names it.',
                $field,
                certifications: [['id' => $certification->public_id, 'name' => $certification->name]],
            );
        }

        return null;
    }

    /**
     * The certifications each of some courses refreshes, as a grant on completion of a class of it reads
     * them: each names the course as its refresher, is renewed by it, and is not retired; by name, in one
     * statement for every course.
     *
     * @param  list<int>  $courseKeys  The courses' row keys.
     * @return array<int, list<Certification>> By the course's row key, each by name; a course that refreshes none is left out.
     */
    private static function refreshedBy(array $courseKeys): array
    {
        $refreshed = [];
        if ($courseKeys === []) {
            return $refreshed;
        }
        foreach (Certification::query()->with('course')->whereIn('refresher_course_id', $courseKeys)->where('renews_by_refresher_course', true)->whereNull('retired_at')->orderBy('name')->orderBy('id')->get()->all() as $certification) {
            $refreshed[(int) $certification->refresher_course_id][] = $certification;
        }

        return $refreshed;
    }

    /**
     * What a field the certifications refuse says.
     *
     * @param  non-empty-list<Certification>  $missing  What the person lacks.
     */
    private static function lacks(array $missing): string
    {
        return 'Does not hold '.self::names($missing).'.';
    }

    /**
     * What a refusal says of each seat a person holds in a class that grants what is missing but meets too
     * late to give it before the class starts (EVT-12), each sentence with a leading space; empty for none.
     *
     * @param  array<int, ClassSeat>  $late  The seats, by the certification's row key.
     * @param  bool  $another  Whether another registers them, so the seat is theirs and not the caller's.
     */
    private function lateWords(array $late, bool $another): string
    {
        $words = '';
        foreach ($late as $seat) {
            $day = $seat->firstStart === null ? '' : ' on '.$this->eventDays->local($seat->firstStart)->format('l, F j');
            $words .= ' '.($another ? 'Their' : 'Your')." seat in {$this->events->rulesOf($seat->event)->title}{$day} ends after this class starts, so it does not count.";
        }

        return $words;
    }

    /**
     * Certifications' names as a sentence lists them: one, two joined by "and", or more with commas.
     *
     * @param  non-empty-list<Certification>  $certifications  The certifications.
     */
    private static function names(array $certifications): string
    {
        $names = array_map(static fn (Certification $certification): string => $certification->name, $certifications);
        $last = array_pop($names);

        return $names === [] ? $last : implode(', ', $names).' and '.$last;
    }

    /**
     * What a field the age line refuses says.
     *
     * @param  AgeLine  $line  The line.
     */
    private static function why(AgeLine $line): string
    {
        return $line === AgeLine::WithGuardian ? 'Comes with a guardian.' : 'Not open to this age.';
    }

    /**
     * Whether anyone is registered already, and whether the seats left take everyone: the people let in
     * with a walk-in code take their seats whatever is left.
     *
     * @param  Event  $event  The event.
     * @param  list<Person>  $people  The people.
     * @param  ?Person  $registrar  Who registers them; null for an integration key.
     * @param  int  $guestCount  How many guests come with them.
     * @param  ?EventWaitlistEntry  $offer  The place on the waitlist with an offer the seats may take; null for none.
     * @param  bool  $walkIn  Whether an event walk-in code lets the person in.
     * @param  RegistrationCheckReads  $reads  The reads of the call, which keep each person's registrations at its events once read.
     */
    private function twiceOrFull(Event $event, array $people, ?Person $registrar, int $guestCount, ?EventWaitlistEntry $offer, bool $walkIn, RegistrationCheckReads $reads): ?Refusal
    {
        $unread = array_values(array_filter(array_map(static fn (Person $person): int => $person->id, $people), static fn (int $key): bool => ! isset($reads->live[$key])));
        if ($unread !== []) {
            $held = $this->registrations->liveEventKeysOfEach($unread, $reads->eventKeys());
            foreach ($unread as $key) {
                $reads->live[$key] = array_fill_keys($held[$key] ?? [], true);
            }
        }
        foreach ($people as $place => $person) {
            if (isset($reads->live[$person->id][$event->id])) {
                return new Refusal(RefusalCode::AlreadyRegistered, $person->id === $registrar?->id
                    ? 'You are registered for this event already.'
                    : "{$person->display_name} is registered for this event already.", 'The person holds a registration for the event that was not canceled.', self::field($place, 'Registered already.'));
            }
        }

        return $walkIn ? null : $this->full($event, count($people) + $guestCount, $offer, $reads);
    }

    /**
     * How many guests one registration may bring at an event now (R569): none at a class whose course
     * requires a certification before registering (CERT-5).
     *
     * @param  Event  $event  The event.
     */
    public function guestLimitOf(Event $event): int
    {
        return GuestRule::limitOf($event, $this->events->rulesOf($event), $event->course_id !== null && $this->certifications->requiredOf([$event->course_id]) !== []);
    }

    /**
     * Whether the event takes this many guests now (R569): asked among the checks of registering, and
     * again of a purchase of seats before it is paid or completed, since a class's course may have come to
     * require a certification meanwhile.
     *
     * @param  Event  $event  The event.
     * @param  int  $guestCount  How many guests are asked.
     * @return ?Refusal `guestsNotAllowed` naming `guestCount`.
     */
    public function guestsRefusal(Event $event, int $guestCount): ?Refusal
    {
        if ($guestCount === 0) {
            return null;
        }
        $limit = $this->guestLimitOf($event);
        if ($guestCount <= $limit) {
            return null;
        }
        $words = $limit === 0 ? 'This event takes no guests.' : ($limit === 1 ? 'Each person may bring one guest to this event.' : "Each person may bring up to {$limit} guests to this event.");

        return new Refusal(RefusalCode::GuestsNotAllowed, $words, "Guests asked: {$guestCount}; this event takes {$limit}.", ['guestCount' => $words]);
    }

    /**
     * Whether the seats left take some more people.
     *
     * @param  Event  $event  The event, its row locked where the answer is relied on.
     * @param  int  $asked  How many seats are asked.
     * @param  ?EventWaitlistEntry  $offer  A place on the waitlist with an offer, which may take the limit less
     *                                      what is taken but the waitlist's seats and the other places'
     *                                      offers not shared, and never more than it asks; null for none.
     * @param  ?RegistrationCheckReads  $reads  The reads of the call, which keep the seats taken at its events once read; null to read them for this event alone.
     */
    private function full(Event $event, int $asked, ?EventWaitlistEntry $offer = null, ?RegistrationCheckReads $reads = null): ?Refusal
    {
        $reads = self::readsOf($event, $reads);
        // The limit as it is read now: a class's is its course's, and may be lower than what is taken. An
        // event limited by its levels is held to each level's number alone ({@see chosenLevels()}).
        $rules = $this->rulesIn($reads, $event);
        $limit = $rules->seats;
        if ($limit === null || $rules->limitedByLevels()) {
            return null;
        }
        $left = $offer === null
            ? $limit - (($reads->seatsTaken ??= $this->seats->of($reads->eventKeys()))[$event->id] ?? 0)
            : min($offer->quantity, $limit - ($this->seats->without([self::WAITLIST_SEATS], [$event->id])[$event->id] ?? 0) - $this->waitlist->offeredSeats($event, $offer));
        if ($left >= $asked) {
            return null;
        }

        return new Refusal(RefusalCode::EventFull, $left <= 0
            ? 'This event is full.'
            : ($left === 1 ? 'Only one seat is left at this event, too few for everyone in this registration.' : "Only {$left} seats are left at this event, too few for everyone in this registration."), "Seats left: {$left}; asked: {$asked}.");
    }

    /**
     * The age a person's band starts at on the day of the first meeting (AGE-1, AGE-6): the band of their
     * date of birth; with none on record, the oldest band, as an adult, unless an age saved in its place,
     * or the band a plan added them as, says they are under 18 (AGR-8), whose band is then not known, so null.
     *
     * @param  Person  $person  The person, on record or as typed.
     * @param  list<EventMeeting>  $meetings  The event's meetings, the first first; at least one.
     * @param  ?RegistrationCheckReads  $reads  The reads of the call, which keep what is on record of each person's age once read; null for a person as typed.
     */
    private function bandStart(Person $person, array $meetings, ?RegistrationCheckReads $reads = null): ?int
    {
        $start = $meetings[0]->starts_at->toDateTimeImmutable();
        if ($person->date_of_birth !== null) {
            return $this->ages->getBandAt($person, $start)?->from;
        }
        if ($person->exists && $this->minors->isUnder18OnDate($reads === null ? $this->minors->getAgeOnRecord($person) : ($reads->ages[$person->id] ??= $this->minors->getAgeOnRecord($person)), $start)) {
            return null;
        }
        $bands = $this->ages->listBands();

        return $bands[count($bands) - 1]->from;
    }

    /**
     * Whether no band of the event's has a line but alone, so its age is never asked.
     *
     * @param  AgeLines  $lines  The event's age lines.
     */
    private function everyBandAlone(AgeLines $lines): bool
    {
        foreach ($this->ages->listBands() as $band) {
            if ($lines->lineFor($band->from) !== AgeLine::Alone) {
                return false;
            }
        }

        return true;
    }

    /**
     * The field a refusal about one person names: the path's person first, then each child sent.
     *
     * @param  int  $place  The person's place among those registered together.
     * @param  string  $why  What is wrong.
     * @return array<string, string>
     */
    private static function field(int $place, string $why): array
    {
        return [$place === 0 ? 'personId' : 'attendeeIds.'.($place - 1) => $why];
    }
}
