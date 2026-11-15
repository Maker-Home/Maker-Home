<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Agreements\Agreements;
use App\Contracts\People\Guardianships;
use App\Contracts\People\PersonAges;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\EventGround\AgeLine;
use App\Enums\Events\EventAudience;
use App\Enums\Events\EventPriceFor;
use App\Enums\Events\EventRegistration;
use App\Enums\Events\EventState;
use App\Models\Agreements\AgreementVersion;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Services\Agreements\AgreementBook;
use App\Services\EventGround\EventTermsReader;
use App\Services\Events\EventBook;
use App\Services\Memberships\MembershipDays;
use App\Support\Events\EventsForMembers;
use App\Support\Events\SeatsTaken;
use App\Support\PeopleSets\PeopleSets;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationSettings;

/**
 * The checks of registering for an event (docs/design.md EVT-3, EVT-6, EVT-12, AGE-6, AGR-4; proposal N5
 * of the plan), in their order, each refusing in plain words with what is missing and how to get it: that
 * people register for the event here and registration is open; the audience, for an event for members;
 * the age line of each person's band on the day of the first meeting, a person who comes with a guardian
 * coming with one registered in the same call; the waiver, current or signed in the same call; that
 * nobody is registered twice; and the seats. Certifications and an unpaid fee are not checked yet.
 *
 * It writes nothing. Its answers are relied on only inside the transaction that holds the event's lock,
 * where the seats cannot change under them; the calendar asks them outside one, as a forecast.
 */
final readonly class RegistrationChecks
{
    /**
     * @param  EventBook  $events  An event's meetings and age lines.
     * @param  EventTermsReader  $terms  When registration closes.
     * @param  SeatsTaken  $seats  The seats taken.
     * @param  RegistrationReader  $registrations  Who is registered already.
     * @param  PeopleSets  $sets  Who is a member in good standing or in grace.
     * @param  PersonAges  $ages  A person's age on a day, and the bands.
     * @param  Guardianships  $guardians  A person's guardians on record.
     * @param  Agreements  $agreements  Whether a person is current in the waiver.
     * @param  AgreementBook  $agreementBook  The waiver and its current version.
     * @param  SettingsReader  $settings  Which agreement is the waiver.
     * @param  MembershipDays  $days  The moment now.
     */
    public function __construct(
        private EventBook $events,
        private EventTermsReader $terms,
        private SeatsTaken $seats,
        private RegistrationReader $registrations,
        private PeopleSets $sets,
        private PersonAges $ages,
        private Guardianships $guardians,
        private Agreements $agreements,
        private AgreementBook $agreementBook,
        private SettingsReader $settings,
        private MembershipDays $days,
    ) {}

    /**
     * The first check that refuses some people registering together, in the order of proposal N5; null
     * where none does.
     *
     * @param  Event  $event  The event.
     * @param  list<Person>  $people  Who would be registered, the person the call names first.
     * @param  Person  $registrar  Who registers them.
     * @param  bool  $signsWaiver  Whether the call signs the waiver for whoever is not current in it.
     * @return ?Refusal `registrationNotHere`, `eventCanceled`, `eventEnded` or `registrationClosed` for
     *                  the event; `audienceExcludes`, `ageLineExcludes`, `guardianNeeded` or
     *                  `agreementNeeded` naming the person; `alreadyRegistered`; `eventFull`.
     */
    public function firstRefusal(Event $event, array $people, Person $registrar, bool $signsWaiver): ?Refusal
    {
        $meetings = $this->events->meetingsOf([$event])[$event->id] ?? [];
        $refusal = $this->open($event, $meetings);
        if ($refusal !== null) {
            return $refusal;
        }
        foreach ($people as $place => $person) {
            $refusal = $this->audience($event, $person, $registrar, $place);
            if ($refusal !== null) {
                return $refusal;
            }
        }
        $lines = $this->events->rulesOf($event)->whoCanCome->ageLines;
        foreach ($people as $place => $person) {
            $refusal = $this->ageLine($lines->lineFor($this->bandStart($person, $meetings) ?? -1), $person, $registrar, $people, $place, $meetings);
            if ($refusal !== null) {
                return $refusal;
            }
        }
        $refusal = $this->waiver($event, $people, $registrar, $signsWaiver);
        if ($refusal !== null) {
            return $refusal;
        }

        return $this->twiceOrFull($event, $people, $registrar);
    }

    /**
     * The waiver's version a call signs for whoever is not current in it; null where the event asks none.
     *
     * @param  Event  $event  The event.
     * @return AgreementVersion|Refusal|null A refusal with code `agreementNeeded` where the event asks the
     *                                       waiver and no agreement is named as the waiver.
     */
    public function waiverVersion(Event $event): AgreementVersion|Refusal|null
    {
        if (! $this->events->rulesOf($event)->waiverAsked) {
            return null;
        }
        $key = $this->settings->text(RegistrationSettings::WAIVER_AGREEMENT);
        $agreement = $key === '' ? null : $this->agreementBook->find($key);
        if ($agreement === null) {
            return new Refusal(RefusalCode::AgreementNeeded, 'This event asks for the waiver, which is not set up yet, so nobody can register for it. Please ask an admin.', 'The setting '.RegistrationSettings::WAIVER_AGREEMENT.' names no agreement.');
        }

        return $this->agreementBook->currentVersions([$agreement])[$agreement->id];
    }

    /**
     * The agreement a refusal of these checks says is missing, as a screen offers it to be signed
     * (docs/design.md EVT-3, AGR-4): the waiver's key and the number of its current version, for a
     * refusal with code `agreementNeeded` where the waiver is set up; null for any other refusal, and
     * where no agreement is named as the waiver, since then there is nothing to sign. The waiver is the
     * one agreement these checks ask for.
     *
     * @param  Event  $event  The event the refusal was for.
     * @param  Refusal  $refusal  What the checks answered.
     * @return ?array{key: string, versionNumber: int}
     */
    public function missingAgreement(Event $event, Refusal $refusal): ?array
    {
        if ($refusal->code !== RefusalCode::AgreementNeeded) {
            return null;
        }
        $version = $this->waiverVersion($event);
        if (! $version instanceof AgreementVersion) {
            return null;
        }

        return ['key' => $this->agreementBook->agreementOf($version)->key, 'versionNumber' => $version->number];
    }

    /**
     * Who is not current in the waiver an event asks, of some people.
     *
     * @param  AgreementVersion  $version  The waiver's current version.
     * @param  list<Person>  $people  The people.
     * @return list<Person> In the order given.
     */
    public function notCurrent(AgreementVersion $version, array $people): array
    {
        $agreement = $this->agreementBook->agreementOf($version);
        $now = $this->days->now();

        return array_values(array_filter($people, fn (Person $person): bool => ! $this->agreements->isCurrent($person, $agreement, $now)));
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
     * Whether people register for the event here and registration is open now.
     *
     * @param  Event  $event  The event.
     * @param  list<EventMeeting>  $meetings  Its meetings, the first first.
     */
    private function open(Event $event, array $meetings): ?Refusal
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
            return new Refusal(RefusalCode::RegistrationNotHere, $event->registration === EventRegistration::None
                ? 'Nobody registers for this event. Just come.'
                : 'This event is run elsewhere. Its description says how to sign up.', "The event's registration is {$event->registration->value}.");
        }
        if ($this->events->isOver($meetings)) {
            return EventBook::ended();
        }
        $closesAt = $this->terms->termsOf($event, $meetings)->closesAt;
        if ($closesAt === null || $this->days->now() >= $closesAt) {
            return new Refusal(RefusalCode::RegistrationClosed, 'Registration for this event has closed.', 'Registration closes when the first meeting starts.');
        }

        return null;
    }

    /**
     * Whether a person is in the audience of an event for members.
     *
     * @param  Event  $event  The event.
     * @param  Person  $person  The person.
     * @param  Person  $registrar  Who registers them.
     * @param  int  $place  The person's place among those registered together.
     */
    private function audience(Event $event, Person $person, Person $registrar, int $place): ?Refusal
    {
        if ($this->events->rulesOf($event)->whoCanCome->audience !== EventAudience::Members || $this->priceFor($person) === EventPriceFor::Member) {
            return null;
        }
        $audience = (new EventsForMembers)->audience();
        $who = $person->id === $registrar->id ? 'you are not' : "{$person->name} is not";

        return new Refusal(RefusalCode::AudienceExcludes, "This event is for {$audience->key->words()}, and {$who} one now. A membership in good standing opens it.", "The person is not in the set {$audience->key->value}.", self::field($place, 'Not in the audience.'), audience: $audience);
    }

    /**
     * Whether a person's age line lets them come: alone, with a guardian registered in the same call, or
     * not at all; a person whose age is not known is refused where the event asks an age.
     *
     * @param  AgeLine  $line  The line of the person's band on the day of the first meeting, or the line of an unknown age.
     * @param  Person  $person  The person.
     * @param  Person  $registrar  Who registers them.
     * @param  list<Person>  $people  Everyone registered together.
     * @param  int  $place  The person's place among them.
     * @param  list<EventMeeting>  $meetings  The event's meetings, the first first.
     */
    private function ageLine(AgeLine $line, Person $person, Person $registrar, array $people, int $place, array $meetings): ?Refusal
    {
        $self = $person->id === $registrar->id;
        $start = $meetings[0]->starts_at->toDateTimeImmutable();
        if ($this->ages->ageOn($person, $start) === null) {
            if ($this->everyBandAlone($meetings)) {
                return null;
            }

            return new Refusal(RefusalCode::AgeLineExcludes, $self
                ? 'This event depends on age, and your date of birth is not on record. Add it to your profile, then register.'
                : "This event depends on age, and the date of birth of {$person->name} is not on record. Add it to their profile, then register them.", 'The person has no date of birth, and the event has a line that is not alone.', self::field($place, 'No date of birth on record.'));
        }
        if ($line === AgeLine::NotAtAll) {
            return new Refusal(RefusalCode::AgeLineExcludes, $self
                ? 'This event is not open to people of your age on the day it starts.'
                : "This event is not open to people of the age {$person->name} will be on the day it starts.", 'The age line of the band is notAtAll.', self::field($place, 'Not open to this age.'));
        }
        if ($line === AgeLine::WithGuardian) {
            $together = array_map(static fn (Person $other): int => $other->id, $people);
            foreach ($this->guardians->guardiansOf($person) as $guardian) {
                if ($guardian->id !== $person->id && in_array($guardian->id, $together, true)) {
                    return null;
                }
            }

            return new Refusal(RefusalCode::GuardianNeeded, $self
                ? 'At your age this event is attended with a guardian. Your guardian registers you together with themselves.'
                : "At the age of {$person->name} this event is attended with a guardian, who registers them together with themselves.", 'The age line of the band is withGuardian, and no guardian on record is registered in the same call.', self::field($place, 'Comes with a guardian.'));
        }

        return null;
    }

    /**
     * Whether everyone registered is current in the waiver, or signs it in the same call.
     *
     * @param  Event  $event  The event.
     * @param  list<Person>  $people  The people.
     * @param  Person  $registrar  Who registers them.
     * @param  bool  $signsWaiver  Whether the call signs it.
     */
    private function waiver(Event $event, array $people, Person $registrar, bool $signsWaiver): ?Refusal
    {
        $version = $this->waiverVersion($event);
        if (! $version instanceof AgreementVersion) {
            return $version;
        }
        if ($signsWaiver) {
            return null;
        }
        foreach ($this->notCurrent($version, $people) as $person) {
            $place = array_search($person, $people, true);
            $agreement = $this->agreementBook->agreementOf($version);

            return new Refusal(RefusalCode::AgreementNeeded, $person->id === $registrar->id
                ? "This event asks for the {$agreement->name}, and you have not signed it. Sign it as you register."
                : "This event asks for the {$agreement->name}, and {$person->name} has not signed it. Sign it for them as you register.", "The person is not current in {$agreement->key}.", ['waiver' => 'Sign it as you register.', ...self::field(is_int($place) ? $place : 0, 'Has not signed the waiver.')]);
        }

        return null;
    }

    /**
     * Whether anyone is registered already, and whether the seats left take everyone.
     *
     * @param  Event  $event  The event.
     * @param  list<Person>  $people  The people.
     * @param  Person  $registrar  Who registers them.
     */
    private function twiceOrFull(Event $event, array $people, Person $registrar): ?Refusal
    {
        $live = $this->registrations->liveOfPeople($event->id, array_map(static fn (Person $person): int => $person->id, $people));
        foreach ($people as $place => $person) {
            if (isset($live[$person->id])) {
                return new Refusal(RefusalCode::AlreadyRegistered, $person->id === $registrar->id
                    ? 'You are registered for this event already.'
                    : "{$person->name} is registered for this event already.", 'The person holds a registration for the event that was not canceled.', self::field($place, 'Registered already.'));
            }
        }
        if ($event->seat_limit === null) {
            return null;
        }
        $left = $event->seat_limit - ($this->seats->of([$event->id])[$event->id] ?? 0);
        if ($left >= count($people)) {
            return null;
        }

        return new Refusal(RefusalCode::EventFull, $left <= 0
            ? 'This event is full.'
            : ($left === 1 ? 'Only one seat is left at this event, too few for everyone in this registration.' : "Only {$left} seats are left at this event, too few for everyone in this registration."), "Seats left: {$left}; asked: ".count($people).'.');
    }

    /**
     * The age a person's band starts at on the day of the first meeting; null for an age not known.
     *
     * @param  Person  $person  The person.
     * @param  list<EventMeeting>  $meetings  The event's meetings, the first first; at least one.
     */
    private function bandStart(Person $person, array $meetings): ?int
    {
        $age = $this->ages->ageOn($person, $meetings[0]->starts_at->toDateTimeImmutable());
        if ($age === null) {
            return null;
        }
        foreach ($this->ages->bands() as $band) {
            if ($band->contains($age)) {
                return $band->from;
            }
        }

        return null;
    }

    /**
     * Whether no band of the event's has a line but alone, so its age is never asked.
     *
     * @param  list<EventMeeting>  $meetings  The event's meetings; the event is the first's.
     */
    private function everyBandAlone(array $meetings): bool
    {
        $event = $this->events->byKeys([$meetings[0]->event_id])[0];
        $lines = $this->events->rulesOf($event)->whoCanCome->ageLines;
        foreach ($this->ages->bands() as $band) {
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
        return [$place === 0 ? 'personId' : 'childIds.'.($place - 1) => $why];
    }
}
