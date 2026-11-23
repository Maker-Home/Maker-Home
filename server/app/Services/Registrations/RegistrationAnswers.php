<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Certifications\ClassCertifications;
use App\Contracts\Courses\CourseStudents;
use App\Contracts\People\PersonPhotoFiles;
use App\Contracts\PermissionAnswer;
use App\Enums\Agreements\AgreementSigner;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\EventGround\RegistrationState;
use App\Http\Resources\Calendar\CalendarToSign;
use App\Http\Resources\Certifications\CertificationSummary;
use App\Http\Resources\Courses\CourseSummary;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Payments\PaymentsCharge;
use App\Http\Resources\Registrations\AttendeeSummary;
use App\Http\Resources\Registrations\CanceledRegistration;
use App\Http\Resources\Registrations\CheckInToSign;
use App\Http\Resources\Registrations\EventCheckIn as CheckInAnswer;
use App\Http\Resources\Registrations\NoShowExcuse;
use App\Http\Resources\Registrations\Registrant;
use App\Http\Resources\Registrations\RegistrantMoney;
use App\Http\Resources\Registrations\Registration as RegistrationAnswer;
use App\Http\Resources\Registrations\RegistrationCancellation;
use App\Http\Resources\Registrations\RegistrationsMade as RegistrationsMadeAnswer;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\Certifications\Certification;
use App\Models\Documents\DocumentVersion;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\RefundCredit;
use App\Models\People\Person;
use App\Models\Registrations\EventCheckIn;
use App\Models\Registrations\EventPurchase;
use App\Models\Registrations\EventWalkInCode;
use App\Models\Registrations\Registration;
use App\Services\Agreements\AgreementSignatures;
use App\Services\Documents\AttachedDocumentAnswers;
use App\Services\Events\EventBook;
use App\Services\Events\EventLinks;
use App\Services\Events\EventRules;
use App\Services\Memberships\MembershipDays;
use App\Services\Payments\PaymentsReader;
use App\Support\Api\Caller;
use App\Support\Certifications\ClassCertification;
use App\Support\Events\EventRuleSet;
use App\Support\Memberships\Money as MoneyValue;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationCanceled;
use App\Support\Registrations\RegistrationsMade;

/**
 * The answers of the registrations part (docs/design.md EVT-3, EVT-7, EVT-33, POR-8, ADM-1): a registration with
 * its event and people, when its class pass was last issued, and whether it may be canceled now, by the rule the cancel keeps, what a call to register made with its charge, a cancel with what it gives back, and
 * who is registered for an event with their waiver.
 */
final readonly class RegistrationAnswers
{
    /**
     * @param  RegistrationChecks  $checks  Who is current in an event's waiver.
     * @param  PaymentsReader  $payments  The charge a call ordered.
     * @param  EventRules  $rules  Each event's title, a class's its course's name.
     * @param  EventBook  $events  Each event's meetings.
     * @param  RegistrationTermsReader  $terms  The terms that hold for each registration, which say until when a person cancels it.
     * @param  MembershipDays  $days  Now.
     * @param  ClassPasses  $passes  When each registration's working class pass was issued.
     * @param  PersonPhotoFiles  $photos  Which people registered have a photo the roster shows.
     * @param  AttendanceReader  $attendance  Whether each attended, and its no-show marks.
     * @param  Completions  $completions  What each earned.
     * @param  ClassCertifications  $certifications  The names of what was earned.
     * @param  OnItsWayAnswers  $onItsWay  What each registration rests on, and what rests on it, as the API gives them.
     * @param  EventWalkInCodeColumns  $walkInColumns  Whether a registration and a purchase name their event walk-in code yet.
     * @param  RegistrationNoShows  $noShows  Where each no-show stands on the ladder and for an appeal.
     * @param  WaiverAddressHints  $hints  Where the link to sign the waiver would go, in part.
     * @param  RefundsNotMade  $refundsNotMade  What is owed back of each registration canceled with its event.
     * @param  CourseStudents  $courseStudents  Who has completed a class's course.
     * @param  PermissionAnswer  $permissions  Whether the caller may view the holdings of what the course grants.
     * @param  AgreementSignatures  $signatures  Who still signs what an event asks for each person.
     * @param  RegistrationReader  $reader  The lines of each registration canceled, for what is held of them as credit.
     * @param  AttachedDocumentAnswers  $documents  The documents each class's course carries.
     * @param  EventLinks  $links  The links each event lists of its own, and who is given them.
     */
    public function __construct(
        private RegistrationChecks $checks,
        private PaymentsReader $payments,
        private EventRules $rules,
        private EventBook $events,
        private RegistrationTermsReader $terms,
        private MembershipDays $days,
        private ClassPasses $passes,
        private PersonPhotoFiles $photos,
        private AttendanceReader $attendance,
        private Completions $completions,
        private ClassCertifications $certifications,
        private OnItsWayAnswers $onItsWay,
        private EventWalkInCodeColumns $walkInColumns,
        private RegistrationNoShows $noShows,
        private WaiverAddressHints $hints,
        private RefundsNotMade $refundsNotMade,
        private CourseStudents $courseStudents,
        private PermissionAnswer $permissions,
        private AgreementSignatures $signatures,
        private RegistrationReader $reader,
        private AttachedDocumentAnswers $documents,
        private EventLinks $links,
    ) {}

    /**
     * A registration as its read gives it to the caller (docs/design.md EVT-3, SEC-32): the link that manages
     * one registration, or appeals its no-show, is given who registered it as none, as the link is given it.
     *
     * @param  Registration  $registration  The registration.
     * @param  Caller  $caller  Who reads it.
     */
    public function read(Registration $registration, Caller $caller): RegistrationAnswer
    {
        return $this->reads([$registration], $caller)[0];
    }

    /**
     * Registrations each as its read gives it to the caller ({@see self::read()}), built together in a fixed
     * number of statements however many they are, as an event's `yours` carries the caller's own.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @param  Caller  $caller  Who reads them.
     * @return list<RegistrationAnswer> In the order given.
     */
    public function reads(array $registrations, Caller $caller): array
    {
        $byLink = in_array(TokenScope::ManageRegistrationLink, $caller->scopes, true) || in_array(TokenScope::NoShowAppealLink, $caller->scopes, true);

        return $this->registrations($registrations, $byLink);
    }

    /**
     * The answers for registrations, in the order given.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @param  bool  $byLink  Whether the caller holds the token of the link that manages one: it is given
     *                        who registered it as none, and who is registered as none while the address
     *                        its confirmation went to is not proven.
     * @param  ?Caller  $presentedTo  The caller presented the documents of each class's course they may read, and
     *                                the links of each event they are given, as the list of a person's
     *                                registrations presents them; null for none.
     * @return list<RegistrationAnswer>
     */
    public function registrations(array $registrations, bool $byLink = false, ?Caller $presentedTo = null): array
    {
        if ($registrations === []) {
            return [];
        }
        $events = Event::query()->whereKey(array_values(array_unique(array_map(static fn (Registration $registration): int => $registration->event_id, $registrations))))->get()->keyBy('id');
        $people = $this->people($registrations);
        $sets = $this->rules->of(array_values($events->all()));
        $titles = array_map(static fn (EventRuleSet $set): string => $set->title, $sets);
        $meetings = $this->events->meetingsOf(array_values($events->all()));
        $terms = $this->terms->of($registrations, $events->all(), $meetings);
        $now = $this->days->now();
        $invoiceKeys = array_values(array_filter(array_map(static fn (Registration $registration): ?int => $registration->invoice_id, $registrations)));
        $invoices = $invoiceKeys === [] ? [] : Invoice::query()->whereKey($invoiceKeys)->pluck('public_id', 'id')->all();
        $passes = $this->passes->issuedAtOf(array_map(static fn (Registration $registration): int => $registration->id, $registrations));
        $attended = $this->attendance->of($registrations);
        $onItsWay = $this->onItsWay->ofEach($registrations);
        $noShows = $this->noShows->of($registrations, $attended, $people);
        $keys = self::keysOf($registrations);
        $owed = $this->refundsNotMade->owedOfEach($registrations);
        $courseKeys = array_values(array_unique(array_filter(array_map(static fn (Event $event): ?int => $event->course_id, array_values($events->all())), static fn (?int $key): bool => $key !== null)));
        $documents = $presentedTo === null || $courseKeys === [] ? [] : $this->documents->ofCourses($courseKeys, $presentedTo);
        // Each class's course, named where its documents are given, from what was read of it already (CNT-7).
        $courses = $presentedTo === null ? [] : self::coursesOf($sets);
        // The links each event lists of its own, by the one rule of who is given them (EVT-11), read for the page at once.
        $linked = $presentedTo === null ? [] : $this->links->givenTo($presentedTo, array_values($events->all()));
        $links = $this->links->of($linked);
        $toSign = $presentedTo === null ? [] : $this->toSignOf($registrations, $events->all(), $people, $meetings, $presentedTo);

        return array_map(static function (Registration $registration) use ($events, $people, $invoices, $titles, $byLink, $terms, $now, $passes, $attended, $onItsWay, $noShows, $keys, $owed, $documents, $presentedTo, $toSign, $linked, $links, $courses): RegistrationAnswer {
            $event = $events->get($registration->event_id);
            $person = $people[$registration->person_id] ?? null;
            if (! $event instanceof Event || $person === null) {
                throw new \LogicException('A registration names an event and a person on file.');
            }
            $registrar = $byLink || $registration->registered_by_person_id === null ? null : ($people[$registration->registered_by_person_id] ?? null);
            $keyId = $byLink || $registration->registered_by_integration_key_id === null ? null : PublicId::fromText((string) ($keys[$registration->registered_by_integration_key_id] ?? ''));
            $invoiceId = $registration->invoice_id === null ? null : PublicId::fromText((string) ($invoices[$registration->invoice_id] ?? ''));
            $invoiceId = $invoiceId instanceof PublicId ? $invoiceId : null;

            return new RegistrationAnswer(
                $registration->publicId(),
                $event->publicId(),
                $titles[$event->id],
                $terms[$registration->id]->startsAt,
                $byLink && $registration->address_confirmed_at === null ? null : PersonSummary::of($person),
                $registrar === null ? null : PersonSummary::of($registrar),
                $keyId instanceof PublicId ? $keyId : null,
                $registration->state(),
                $registration->price_for,
                Money::of($registration->price()),
                $invoiceId,
                $registration->without_charge,
                $registration->reason,
                $registration->created_at,
                $registration->confirmed_at,
                $registration->canceled_at,
                $registration->cancel_reason,
                $registration->canceled_at === null && $terms[$registration->id]->personMayCancelAt($now),
                $terms[$registration->id]->startsAt,
                $registration->canceled_at === null ? $terms[$registration->id]->fullRefundUntil : null,
                $registration->guest_count,
                $passes[$registration->id] ?? null,
                $attended[$registration->id]->checkedInAt,
                $attended[$registration->id]->attendance,
                $attended[$registration->id]->submitted ? $registration->completed_at : null,
                $onItsWay[$registration->id]['restsOn'],
                $onItsWay[$registration->id]['heldUp'],
                $noShows[$registration->id] ?? null,
                NoShowExcuse::of($registration, $people, $keys),
                ($owed[$registration->id] ?? null) === null ? null : Money::of($owed[$registration->id]),
                $person->publicId(),
                $registration,
                $presentedTo === null || $event->course_id === null ? null : $courses[$event->id] ?? null,
                $presentedTo === null || $event->course_id === null ? null : $documents[$event->course_id] ?? [],
                isset($toSign[$registration->id]) ? array_map(CalendarToSign::of(...), $toSign[$registration->id]) : null,
                in_array($event->id, $linked, true) ? $links[$event->id] ?? [] : null,
            );
        }, $registrations);
    }

    /**
     * The course each class teaches, by its id and name, from the facts already read of it: no statement
     * more, whatever the number of registrations.
     *
     * @param  array<int, EventRuleSet>  $sets  What each event is, by its row key.
     * @return array<int, CourseSummary> By the row keys of the classes; a general event has none.
     */
    private static function coursesOf(array $sets): array
    {
        $courses = [];
        foreach ($sets as $key => $set) {
            $id = $set->course === null ? null : PublicId::fromText($set->course->id);
            if ($set->course !== null && $id instanceof PublicId) {
                $courses[$key] = new CourseSummary($id, $set->course->name);
            }
        }

        return $courses;
    }

    /**
     * What each registration's person has still to sign for its event, as the one decider gives it
     * ({@see RegistrationChecks::toSignOfEach()}), told only to a caller who may read that person's agreements,
     * as the read of a person's agreements decides it (`members.agreement.view`: the person, their guardian, and
     * a role that holds it): what a person has and has not signed is theirs. Empty for a registration canceled or
     * whose event has ended. Each person is asked once, the permission and what is left alike, so a person's list
     * costs the same whatever the number of their registrations.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @param  array<int, Event>  $events  Their events, by their row keys.
     * @param  array<int, Person>  $people  The people they name, by their row keys.
     * @param  array<int, list<EventMeeting>>  $meetings  The events' meetings, by their row keys.
     * @param  Caller  $caller  Who reads them.
     * @return array<int, list<array{documentId: string, versionNumber: int, title: string}>> By the registrations' row keys; none for one whose person's agreements the caller may not read.
     */
    private function toSignOf(array $registrations, array $events, array $people, array $meetings, Caller $caller): array
    {
        $byPerson = [];
        foreach ($registrations as $registration) {
            $byPerson[$registration->person_id][] = $registration;
        }
        $mayRead = $this->permissions->forOperation($caller, Permission::MembersAgreementView) === true;
        $toSign = [];
        foreach ($byPerson as $personKey => $theirs) {
            $person = $people[$personKey] ?? throw new \LogicException('A registration names a person on file.');
            if (! $mayRead || $this->permissions->forRecord($caller, Permission::MembersAgreementView, $person) !== true) {
                continue;
            }
            $coming = array_values(array_filter($theirs, fn (Registration $registration): bool => $registration->canceled_at === null && ! $this->events->isOver($meetings[$registration->event_id] ?? [])));
            $eventsOf = array_values(array_intersect_key($events, array_flip(array_map(static fn (Registration $registration): int => $registration->event_id, $coming))));
            $left = $eventsOf === [] ? [] : $this->checks->toSignOfEach($eventsOf, $person);
            foreach ($theirs as $registration) {
                $toSign[$registration->id] = in_array($registration, $coming, true) ? $left[$registration->event_id] ?? [] : [];
            }
        }

        return $toSign;
    }

    /**
     * The answer for what a call to register made.
     *
     * @param  RegistrationsMade  $made  What it made.
     */
    public function made(RegistrationsMade $made): RegistrationsMadeAnswer
    {
        return new RegistrationsMadeAnswer(
            $this->registrations($made->registrations),
            $made->charge === null ? null : PaymentsCharge::of($this->payments->chargeView($made->charge)),
        );
    }

    /**
     * The answer for a cancel. What is held as credit of each registration is worked out from the ledger when
     * asked: every credit given back of its lines, as a person's own cancel gives back what cannot go back to
     * the method that paid (EVT-7), less what refunds took back of it since, so the first answer, a repeat and
     * a read of the cancel agree, and money that went back after all is never shown as held too.
     *
     * @param  RegistrationCanceled  $canceled  The cancel.
     * @param  bool  $byLink  Whether the caller holds the token of the link that manages it, as {@see registrations()} takes it.
     */
    public function canceled(RegistrationCanceled $canceled, bool $byLink = false): RegistrationCancellation
    {
        $refund = $canceled->refund;
        $every = [$canceled, ...$canceled->withIt];
        $answers = $this->registrations(array_map(static fn (RegistrationCanceled $each): Registration => $each->registration, $every), $byLink);
        $held = $this->heldAsCredit(array_map(static fn (RegistrationCanceled $each): Registration => $each->registration, $every));
        $heldOf = static fn (Registration $registration): ?Money => ($held[$registration->id]['amount'] ?? 0) > 0 ? Money::of(new MoneyValue($held[$registration->id]['amount'], $registration->price_currency)) : null;
        $heldPayers = static fn (Registration $registration): array => $held[$registration->id]['payers'] ?? [];
        $payerKeys = array_values(array_unique([
            ...array_filter(array_map(static fn (RegistrationCanceled $each): ?int => $each->refund?->person_id, $every), static fn (?int $key): bool => $key !== null),
            ...array_merge([], ...array_map(static fn (RegistrationCanceled $each): array => $heldPayers($each->registration), $every)),
        ]));
        /** @var array<int, Person> $payers */
        $payers = $payerKeys === [] ? [] : Person::query()->whereKey($payerKeys)->get()->keyBy('id')->all();
        $payerOf = static fn (?int $key): ?PublicId => $key === null ? null : ($payers[$key] ?? null)?->publicId();

        return new RegistrationCancellation(
            $answers[0],
            $refund === null ? null : Money::of(new MoneyValue($refund->amount, $refund->currency)),
            $refund?->publicId(),
            array_map(static function (RegistrationCanceled $each, RegistrationAnswer $answer) use ($payerOf, $heldOf, $heldPayers): CanceledRegistration {
                $payers = array_values(array_unique([...($each->refund === null ? [] : [$each->refund->person_id]), ...$heldPayers($each->registration)]));

                return new CanceledRegistration(
                    $each->registration->publicId(),
                    $answer->eventTitle,
                    $each->refund === null ? null : Money::of(new MoneyValue($each->refund->amount, $each->refund->currency)),
                    $each->refund?->publicId(),
                    $heldOf($each->registration),
                    $answer->belongsTo(),
                    count($payers) === 1 ? $payerOf($payers[0]) : null,
                );
            }, $every, $answers),
            $heldOf($canceled->registration),
            // Billed to one payer only where every refund and every credit of the cancel goes to that one.
            count($payerKeys) === 1 ? $payerOf($payerKeys[0]) : null,
        );
    }

    /**
     * What the ledger holds as credit given back of each registration's lines, with whose credit it is: every
     * credit that names one of its lines as given back of it. Read in two statements however many there are.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @return array<int, array{amount: int, payers: list<int>}> By the registration's row key; one with no credit is left out.
     */
    private function heldAsCredit(array $registrations): array
    {
        $byLine = [];
        foreach ($registrations as $registration) {
            foreach ($this->reader->linesOf($registration) as $line) {
                $byLine[$line->id] = $registration->id;
            }
        }
        if ($byLine === []) {
            return [];
        }
        $held = [];
        $credits = Credit::query()->whereIn('given_back_of_line_id', array_keys($byLine))->orderBy('id')->get();
        $takenBack = RefundCredit::query()->whereIn('credit_id', $credits->pluck('id')->all())->selectRaw('credit_id, sum(amount) as amount')->groupBy('credit_id')->pluck('amount', 'credit_id')->all();
        foreach ($credits as $credit) {
            $left = $credit->amount - (int) ($takenBack[$credit->id] ?? 0);
            if ($left <= 0) {
                continue;
            }
            $key = $byLine[(int) $credit->given_back_of_line_id];
            $held[$key]['amount'] = ($held[$key]['amount'] ?? 0) + $left;
            $held[$key]['payers'] = array_values(array_unique([...($held[$key]['payers'] ?? []), $credit->payer_person_id]));
        }

        return $held;
    }

    /**
     * The roster of an event, in the order given: who is registered, with whether they are current in its
     * waiver, whether the roster's photo of them is given (only for a registration confirmed, of a person
     * with a private photo or one they gave), whether they attended and when they were last checked
     * in, when the class pass that works was last issued (EVT-33), their no-show marks, and their mark of
     * completion; and, to an admin who reads it whole, what each
     * registration rests on and what rests on it (CERT-5), and who let its person in with an event walk-in code (EVT-40); and where the
     * link to sign the waiver would go, in part, to a caller who reads the roster (AGR-6); and, to a caller
     * who may see a person's money, what of a canceled registration is not refunded yet and the payment it
     * is owed on (EVT-8); and, to a caller who may view the holdings of every certification the class's
     * course grants, a holding limited to the course counting, whether each person has completed the
     * course, holding all of them counting now (EVT-1), read for all of them at once.
     *
     * @param  Event  $event  The event.
     * @param  list<Registration>  $registrations  Its registrations.
     * @param  bool  $whole  Whether the caller reads the roster whole, as an admin; false for an instructor,
     *                       who is not given when each was made.
     * @param  ?Caller  $caller  Who is calling, who is given whether each completed the course where they may be; null for nobody, who is given none.
     * @return list<Registrant>
     */
    public function registrants(Event $event, array $registrations, bool $whole = true, ?Caller $caller = null): array
    {
        $people = $this->people($registrations);
        $version = $this->checks->waiverVersion($event);
        ['waiver' => $waiverParts, 'toSign' => $toSign] = $this->signingOf($event, $version, array_values(array_intersect_key($people, array_flip(array_map(static fn (Registration $registration): int => $registration->person_id, $registrations)))));
        $stillToSign = $waiverParts === null ? null : array_map(static fn (array $parts): array => $parts['stillToSign'], $waiverParts);
        $notCurrent = $version instanceof DocumentVersion ? array_keys(array_filter($stillToSign ?? [], static fn (array $missing): bool => $missing !== [])) : [];
        $asked = $version instanceof DocumentVersion || $version instanceof Refusal;
        $confirmed = array_values(array_filter($registrations, static fn (Registration $registration): bool => $registration->state() === RegistrationState::Confirmed));
        $withPhoto = $this->photos->rosterHolders(array_values(array_unique(array_map(static fn (Registration $registration): int => $registration->person_id, $confirmed))));

        $attended = $this->attendance->of($registrations);
        $earned = $this->completions->earnedOf(array_map(static fn (Registration $registration): int => $registration->id, $registrations));
        $names = $this->certifications->byKeys(array_values(array_unique(array_merge([], ...array_values($earned)))));
        $meetings = [];
        foreach ($this->events->meetingsOf([$event])[$event->id] ?? [] as $meeting) {
            $meetings[$meeting->id] = $meeting->publicId();
        }
        $onItsWay = $whole ? $this->onItsWay->ofEach($registrations) : [];
        $walkInBy = $whole && $this->walkInColumns->areThere() ? self::walkInBy($registrations) : [];
        $registered = array_values(array_filter(array_map(static fn (Registration $registration): ?Person => $people[$registration->person_id] ?? null, $registrations)));
        $hints = $this->hints->hintsOf(array_values(array_filter($registered, static fn (Person $person): bool => in_array($person->id, $notCurrent, true))));
        $guardianOnRecord = $this->hints->guardianOnRecord($registered);
        $owed = $this->refundsNotMade->owedWithPaymentOfEach($registrations);
        $passes = $this->passes->issuedAtOf(array_map(static fn (Registration $registration): int => $registration->id, $registrations));
        $completed = $this->completedOf($event, array_values(array_unique(array_map(static fn (Registration $registration): int => $registration->person_id, $registrations))), $caller);

        return array_map(static function (Registration $registration) use ($event, $people, $notCurrent, $stillToSign, $waiverParts, $toSign, $asked, $version, $withPhoto, $attended, $earned, $names, $meetings, $whole, $onItsWay, $walkInBy, $hints, $guardianOnRecord, $owed, $completed, $passes): Registrant {
            $person = $people[$registration->person_id] ?? throw new \LogicException('A registration names a person on file.');
            $standing = $attended[$registration->id];

            return new Registrant(
                $registration->publicId(),
                AttendeeSummary::of($person, $registration),
                $registration->state(),
                $asked ? ($version instanceof DocumentVersion && ! in_array($person->id, $notCurrent, true)) : null,
                $asked ? ($stillToSign[$person->id] ?? []) : null,
                $asked ? ($waiverParts[$person->id]['signers'] ?? []) : null,
                $toSign[$person->id] ?? [],
                $whole ? $registration->created_at : null,
                $registration->guest_count,
                $passes[$registration->id] ?? null,
                $registration->state() === RegistrationState::Confirmed && isset($withPhoto[$registration->person_id]),
                $standing->attendance,
                $standing->checkedInAt,
                $registration->completed_at,
                array_values(array_map(static fn (ClassCertification $certification): CertificationSummary => new CertificationSummary($certification->id, $certification->name), array_filter(array_map(static fn (int $key): ?ClassCertification => $names[$key] ?? null, $earned[$registration->id] ?? [])))),
                array_values(array_filter(array_map(static fn (int $key): ?PublicId => $meetings[$key] ?? null, $standing->noShowMeetingKeys))),
                $whole ? $onItsWay[$registration->id]['restsOn'] : null,
                $whole ? $onItsWay[$registration->id]['heldUp'] : null,
                $walkInBy[$registration->id] ?? null,
                $hints[$registration->person_id] ?? null,
                isset($guardianOnRecord[$registration->person_id]),
                new RegistrantMoney(
                    ($owed[$registration->id] ?? null) === null ? null : Money::of($owed[$registration->id]['owed']),
                    $owed[$registration->id]['paymentId'] ?? null,
                    $person->publicId(),
                ),
                $completed === null ? null : ($completed[$registration->person_id] ?? false),
                $event,
            );
        }, $registrations);
    }

    /**
     * Whether each of some people has completed the course of a class, for a caller who may view the
     * holdings of every certification it grants, a holding limited to the course counting: in a fixed
     * number of statements however many are asked about. Null for an event of no course or of one that
     * grants nothing, and for a caller who may not view them.
     *
     * @param  Event  $event  The event.
     * @param  list<int>  $personKeys  The people's row keys.
     * @param  ?Caller  $caller  Who is calling; null for nobody.
     * @return ?array<int, bool> By the person's row key.
     */
    private function completedOf(Event $event, array $personKeys, ?Caller $caller): ?array
    {
        if ($caller === null || $event->course_id === null || $caller->isNobody()) {
            return null;
        }
        $granted = Certification::query()->where('course_id', $event->course_id)->whereNull('retired_at')->orderBy('id')->get()->all();
        if ($granted === []) {
            return null;
        }
        foreach ($granted as $certification) {
            if ($this->permissions->forRecord($caller, Permission::CertificationsHoldingView, $certification) !== true) {
                return null;
            }
        }

        return $this->courseStudents->completedAmong($event->course_id, $personKeys);
    }

    /**
     * Who let each of some registrations' people in with an event walk-in code: the code's maker, read
     * through the code the registration names, itself or through its purchase, in a fixed number of
     * statements. Asked only once the columns that name a code are there.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @return array<int, PersonSummary> By the registration's row key; one made without a code is left out.
     */
    private static function walkInBy(array $registrations): array
    {
        $purchaseKeys = array_values(array_filter(array_map(static fn (Registration $registration): ?int => $registration->event_walk_in_code_id === null ? $registration->purchase_id : null, $registrations)));
        $purchaseCodes = $purchaseKeys === [] ? [] : array_map(intval(...), EventPurchase::query()->whereIn('purchase_id', $purchaseKeys)->whereNotNull('event_walk_in_code_id')->pluck('event_walk_in_code_id', 'purchase_id')->all());
        $codeOf = [];
        foreach ($registrations as $registration) {
            $code = $registration->event_walk_in_code_id ?? ($registration->purchase_id === null ? null : ($purchaseCodes[$registration->purchase_id] ?? null));
            if ($code !== null) {
                $codeOf[$registration->id] = $code;
            }
        }
        if ($codeOf === []) {
            return [];
        }
        $makers = array_map(intval(...), EventWalkInCode::query()->whereKey(array_values(array_unique($codeOf)))->pluck('made_by_person_id', 'id')->all());
        $people = Person::query()->whereKey(array_values(array_unique($makers)))->get()->keyBy('id')->all();
        $by = [];
        foreach ($codeOf as $registrationKey => $code) {
            $maker = $people[$makers[$code] ?? 0] ?? null;
            if ($maker instanceof Person) {
                $by[$registrationKey] = PersonSummary::of($maker);
            }
        }

        return $by;
    }

    /**
     * The check-ins of a class, in the order given.
     *
     * @param  Event  $event  The event.
     * @param  list<EventCheckIn>  $checkIns  Its check-ins.
     * @return list<CheckInAnswer>
     */
    public function checkIns(Event $event, array $checkIns): array
    {
        if ($checkIns === []) {
            return [];
        }
        $registrations = Registration::query()->whereKey(array_values(array_unique(array_map(static fn (EventCheckIn $checkIn): int => $checkIn->event_registration_id, $checkIns))))->get()->keyBy('id')->all();
        $people = $this->people(array_values($registrations));
        $meetings = EventMeeting::query()->whereKey(array_values(array_unique(array_map(static fn (EventCheckIn $checkIn): int => $checkIn->event_meeting_id, $checkIns))))->get()->keyBy('id')->all();
        $registered = [];
        foreach ($registrations as $registration) {
            $registered[$registration->person_id] = $people[$registration->person_id] ?? throw new \LogicException('A registration names a person on file.');
        }
        // The waiver is asked once for the page, as the roster asks it: null for an event that asks none,
        // false for everyone where the one it asks is not set up.
        $version = $this->checks->waiverVersion($event);
        ['waiver' => $waiverParts, 'toSign' => $toSign] = $this->signingOf($event, $version, array_values($registered));

        return array_map(static function (EventCheckIn $checkIn) use ($registrations, $registered, $meetings, $version, $waiverParts, $toSign): CheckInAnswer {
            $registration = $registrations[$checkIn->event_registration_id] ?? throw new \LogicException('A check-in names a registration on file.');
            $person = $registered[$registration->person_id];

            return new CheckInAnswer(
                $checkIn->publicId(),
                ($meetings[$checkIn->event_meeting_id] ?? throw new \LogicException('A check-in names a meeting on file.'))->publicId(),
                $registration->publicId(),
                AttendeeSummary::of($person, $registration),
                $registration->guest_count,
                self::guestsPresent($checkIn, $registration),
                $checkIn->arrived_at,
                $checkIn->checked_in_at,
                $version === null ? null : ($version instanceof DocumentVersion && ($waiverParts[$person->id]['stillToSign'] ?? []) === []),
                $waiverParts === null ? null : ($waiverParts[$person->id]['stillToSign'] ?? []),
                $waiverParts === null ? null : ($waiverParts[$person->id]['signers'] ?? []),
                $toSign[$person->id] ?? [],
                $checkIn->late,
                $checkIn->left_early,
                $checkIn->credential_type,
            );
        }, $checkIns);
    }

    /**
     * What an event asks to be signed, for each of some people, read for them all in the one reading of their
     * signatures, whatever the number of people and documents: the parts the waiver takes for each now and who
     * of them still signs, as `waiverStillToSign` and `waiverSigners` say it, null where the event asks none,
     * and every part still to sign for everyone where it asks one that is not set up; and each document it asks
     * that each is not current in, in its order ({@see RegistrationChecks::askedOf()}), with who still signs it.
     *
     * @param  Event  $event  The event.
     * @param  DocumentVersion|Refusal|null  $version  The waiver's current version, as the event asks it.
     * @param  list<Person>  $people  The people.
     * @return array{waiver: ?array<int, array{signers: list<AgreementSigner>, stillToSign: list<AgreementSigner>}>, toSign: array<int, list<CheckInToSign>>} Each by the people's row keys.
     */
    private function signingOf(Event $event, DocumentVersion|Refusal|null $version, array $people): array
    {
        if ($people === []) {
            return ['waiver' => $version === null ? null : [], 'toSign' => []];
        }
        $now = $this->days->now();
        $documents = $this->checks->askedOf($event);
        $asked = [];
        $of = [];
        foreach ($people as $person) {
            foreach ($documents as $place => $one) {
                $of[] = [$person->id, $place];
                $asked[] = [$person, $one['document']];
            }
        }
        $parts = $this->signatures->partsOfEach($asked, $now);
        $waiver = $version === null ? null : [];
        $toSign = [];
        foreach ($of as $key => [$personKey, $place]) {
            $one = $documents[$place];
            if ($version instanceof DocumentVersion && $one['document']->id === $version->document_id) {
                $waiver[$personKey] = $parts[$key];
            }
            if ($parts[$key]['stillToSign'] !== []) {
                $toSign[$personKey][] = new CheckInToSign($one['document']->publicId(), $one['version']->title, $parts[$key]['stillToSign'], $parts[$key]['signers']);
            }
        }
        if ($version instanceof Refusal) {
            $waiver = array_map(static fn (array $signers): array => ['signers' => $signers, 'stillToSign' => $signers], $this->signatures->signersOfEach($people, $now));
        }

        return ['waiver' => $waiver, 'toSign' => $toSign];
    }

    /**
     * How many of a registration's guests came, as a check-in answers it: none while the waiver waits, and
     * never more than the registration now brings. Where the check-in does not keep the number yet, its
     * column's migration pending, every guest the registration brings came.
     *
     * @param  EventCheckIn  $checkIn  The check-in.
     * @param  Registration  $registration  Its registration.
     */
    private static function guestsPresent(EventCheckIn $checkIn, Registration $registration): int
    {
        if ($checkIn->checked_in_at === null) {
            return 0;
        }
        $kept = $checkIn->getAttribute('guests_present');

        return min(is_int($kept) ? $kept : $registration->guest_count, $registration->guest_count);
    }

    /**
     * The public ids of the integration keys that registered some registrations or excused their no-shows,
     * read in one statement, and none where no key did. A registration read before a column was there names no key.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @return array<int, string> By the key's row key.
     */
    private static function keysOf(array $registrations): array
    {
        $keys = array_values(array_unique(array_filter(array_merge(...array_map(static fn (Registration $registration): array => [$registration->registered_by_integration_key_id, $registration->no_show_excused_by_integration_key_id], $registrations)))));

        return $keys === [] ? [] : IntegrationKey::query()->whereKey($keys)->pluck('public_id', 'id')->all();
    }

    /**
     * The people the registrations name, by row key: who is registered, who registered them, and the admin
     * who excused a no-show.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @return array<int, Person>
     */
    private function people(array $registrations): array
    {
        $keys = [];
        foreach ($registrations as $registration) {
            $keys[] = $registration->person_id;
            if ($registration->registered_by_person_id !== null) {
                $keys[] = $registration->registered_by_person_id;
            }
            if ($registration->no_show_excused_by_person_id !== null) {
                $keys[] = $registration->no_show_excused_by_person_id;
            }
        }

        return Person::query()->whereKey(array_values(array_unique($keys)))->get()->keyBy('id')->all();
    }
}
