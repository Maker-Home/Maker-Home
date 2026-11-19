<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Certifications\ClassCertifications;
use App\Contracts\NoShows\NoShows;
use App\Contracts\People\PersonPhotoFiles;
use App\Enums\EventGround\Attendance;
use App\Enums\EventGround\RegistrationState;
use App\Http\Resources\Certifications\CertificationSummary;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Payments\PaymentsCharge;
use App\Http\Resources\Registrations\AttendeeSummary;
use App\Http\Resources\Registrations\CanceledRegistration;
use App\Http\Resources\Registrations\EventCheckIn as CheckInAnswer;
use App\Http\Resources\Registrations\NoShowExcuse;
use App\Http\Resources\Registrations\Registrant;
use App\Http\Resources\Registrations\RegistrantCertifications;
use App\Http\Resources\Registrations\RegistrantMoney;
use App\Http\Resources\Registrations\Registration as RegistrationAnswer;
use App\Http\Resources\Registrations\RegistrationCancellation;
use App\Http\Resources\Registrations\RegistrationNoShow;
use App\Http\Resources\Registrations\RegistrationsMade as RegistrationsMadeAnswer;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\Agreements\AgreementVersion;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\Ledger\Invoice;
use App\Models\People\Person;
use App\Models\Registrations\EventCheckIn;
use App\Models\Registrations\EventPurchase;
use App\Models\Registrations\EventWalkInCode;
use App\Models\Registrations\Registration;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Events\EventBook;
use App\Services\Events\EventRules;
use App\Services\Memberships\MembershipDays;
use App\Services\NoShows\NoShowAppealStandings;
use App\Services\Payments\PaymentsReader;
use App\Support\Certifications\ClassCertification;
use App\Support\Events\EventRuleSet;
use App\Support\Memberships\Money as MoneyValue;
use App\Support\NoShows\NoShow;
use App\Support\NoShows\NoShowAppealStanding;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationAttendance;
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
     * @param  NoShows  $noShows  Where each no-show stands on the ladder.
     * @param  WaiverAddressHints  $hints  Where the link to sign the waiver would go, in part.
     * @param  RefundsNotMade  $refundsNotMade  What is owed back of each registration canceled with its event.
     * @param  NoShowAppealStandings  $appeals  Where each no-show stands for an appeal.
     * @param  CertificationHoldings  $holdings  Who holds every certification required to enter, as the onboarding tool reads it.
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
        private NoShows $noShows,
        private WaiverAddressHints $hints,
        private RefundsNotMade $refundsNotMade,
        private NoShowAppealStandings $appeals,
        private CertificationHoldings $holdings,
    ) {}

    /**
     * The answers for registrations, in the order given.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @param  bool  $byLink  Whether the caller holds the token of the link that manages one: it is given
     *                        who registered it as none, and who is registered as none while the address
     *                        its confirmation went to is not proven.
     * @return list<RegistrationAnswer>
     */
    public function registrations(array $registrations, bool $byLink = false): array
    {
        if ($registrations === []) {
            return [];
        }
        $events = Event::query()->whereKey(array_values(array_unique(array_map(static fn (Registration $registration): int => $registration->event_id, $registrations))))->get()->keyBy('id');
        $people = $this->people($registrations);
        $titles = array_map(static fn (EventRuleSet $set): string => $set->title, $this->rules->of(array_values($events->all())));
        $meetings = $this->events->meetingsOf(array_values($events->all()));
        $terms = $this->terms->of($registrations, $events->all(), $meetings);
        $now = $this->days->now();
        $invoiceKeys = array_values(array_filter(array_map(static fn (Registration $registration): ?int => $registration->invoice_id, $registrations)));
        $invoices = $invoiceKeys === [] ? [] : Invoice::query()->whereKey($invoiceKeys)->pluck('public_id', 'id')->all();
        $passes = $this->passes->issuedAtOf(array_map(static fn (Registration $registration): int => $registration->id, $registrations));
        $attended = $this->attendance->of($registrations);
        $onItsWay = $this->onItsWay->ofEach($registrations);
        $ladder = $this->ladderOf($registrations, $attended, $people);
        $appeals = $this->appealsOf($registrations, $attended, $ladder);
        $keys = self::keysOf($registrations);
        $owed = $this->refundsNotMade->owedOfEach($registrations);

        return array_map(static function (Registration $registration) use ($events, $people, $invoices, $titles, $byLink, $terms, $now, $passes, $attended, $onItsWay, $ladder, $appeals, $keys, $owed): RegistrationAnswer {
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
                $attended[$registration->id]->attendance === Attendance::NoShow ? RegistrationNoShow::of($registration, $ladder[$registration->id] ?? null, $appeals[$registration->id] ?? null) : null,
                NoShowExcuse::of($registration, $people),
                ($owed[$registration->id] ?? null) === null ? null : Money::of($owed[$registration->id]),
                $person->publicId(),
                $registration,
            );
        }, $registrations);
    }

    /**
     * Where each of some registrations that are no-shows stands on the ladder (EVT-21), its people's
     * ladders read together.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @param  array<int, RegistrationAttendance>  $attended  Each one's attendance, by row key.
     * @param  array<int, Person>  $people  The people they name, by row key.
     * @return array<int, NoShow> By the registration's row key; one that is no no-show, or on no ladder, is left out.
     */
    private function ladderOf(array $registrations, array $attended, array $people): array
    {
        $missed = [];
        foreach ($registrations as $registration) {
            $person = $people[$registration->person_id] ?? null;
            if ($person !== null && $attended[$registration->id]->attendance === Attendance::NoShow) {
                $missed[$person->id] = $person;
            }
        }
        if ($missed === []) {
            return [];
        }
        $ladder = [];
        foreach ($this->noShows->of(array_values($missed)) as $noShows) {
            foreach ($noShows as $noShow) {
                $ladder[$noShow->registration->id] = $noShow;
            }
        }

        return $ladder;
    }

    /**
     * Where each of some registrations that are no-shows stands for an appeal (EVT-22), read together.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @param  array<int, RegistrationAttendance>  $attended  Each one's attendance, by row key.
     * @param  array<int, NoShow>  $ladder  Where each no-show stands on the ladder, by the registration's row key.
     * @return array<int, NoShowAppealStanding> By the registration's row key; one that is no no-show is left out.
     */
    private function appealsOf(array $registrations, array $attended, array $ladder): array
    {
        $missed = [];
        $counts = [];
        foreach ($registrations as $registration) {
            if ($attended[$registration->id]->attendance === Attendance::NoShow) {
                $missed[$registration->id] = $registration;
                $noShow = $ladder[$registration->id] ?? null;
                $counts[$registration->id] = $noShow !== null && $noShow->counts;
            }
        }

        return $this->appeals->of($missed, $counts);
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
     * The answer for a cancel.
     *
     * @param  RegistrationCanceled  $canceled  The cancel.
     * @param  bool  $byLink  Whether the caller holds the token of the link that manages it, as {@see registrations()} takes it.
     */
    public function canceled(RegistrationCanceled $canceled, bool $byLink = false): RegistrationCancellation
    {
        $refund = $canceled->refund;
        $every = [$canceled, ...$canceled->withIt];
        $answers = $this->registrations(array_map(static fn (RegistrationCanceled $each): Registration => $each->registration, $every), $byLink);
        $payerKeys = array_values(array_unique(array_filter(array_map(static fn (RegistrationCanceled $each): ?int => $each->refund?->person_id, $every), static fn (?int $key): bool => $key !== null)));
        /** @var array<int, Person> $payers */
        $payers = $payerKeys === [] ? [] : Person::query()->whereKey($payerKeys)->get()->keyBy('id')->all();
        $payerOf = static fn (?int $key): ?PublicId => $key === null ? null : ($payers[$key] ?? null)?->publicId();

        return new RegistrationCancellation(
            $answers[0],
            $refund === null ? null : Money::of(new MoneyValue($refund->amount, $refund->currency)),
            $refund?->publicId(),
            array_map(static fn (RegistrationCanceled $each, RegistrationAnswer $answer): CanceledRegistration => new CanceledRegistration(
                $each->registration->publicId(),
                $answer->eventTitle,
                $each->refund === null ? null : Money::of(new MoneyValue($each->refund->amount, $each->refund->currency)),
                $each->refund?->publicId(),
                $answer->belongsTo(),
                $payerOf($each->refund?->person_id),
            ), $every, $answers),
            // Billed to one payer only where every refund of the cancel goes back to that one.
            count($payerKeys) === 1 ? $payerOf($payerKeys[0]) : null,
        );
    }

    /**
     * The roster of an event, in the order given: who is registered, with whether they are current in its
     * waiver, whether the roster's photo of them is given (only for a registration confirmed, of a person
     * with an orientation photo or one they gave), whether they attended and when they were last checked
     * in, their no-show marks, and their mark of completion; and, to an admin who reads it whole, what each
     * registration rests on and what rests on it (CERT-5), and who let its person in with an event walk-in code (EVT-40); and where the
     * link to sign the waiver would go, in part, to a caller who reads the roster (AGR-6); and, to a caller
     * who may see a person's money, what of a canceled registration is not refunded yet and the payment it
     * is owed on (EVT-8); and, to a caller who may see everyone's holdings, whether each person holds every
     * certification required to enter (MEM-22), read for all of them at once.
     *
     * @param  Event  $event  The event.
     * @param  list<Registration>  $registrations  Its registrations.
     * @param  bool  $whole  Whether the caller reads the roster whole, as an admin; false for an instructor,
     *                       who is not given when each was made.
     * @return list<Registrant>
     */
    public function registrants(Event $event, array $registrations, bool $whole = true): array
    {
        $people = $this->people($registrations);
        $version = $this->checks->waiverVersion($event);
        $notCurrent = $version instanceof AgreementVersion ? array_map(static fn (Person $person): int => $person->id, $this->checks->notCurrent($version, array_values($people))) : [];
        $asked = $version instanceof AgreementVersion || $version instanceof Refusal;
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
        $holdsToEnter = $this->holdersToEnter(array_values(array_unique(array_map(static fn (Registration $registration): int => $registration->person_id, $registrations))));

        return array_map(static function (Registration $registration) use ($event, $people, $notCurrent, $asked, $version, $withPhoto, $attended, $earned, $names, $meetings, $whole, $onItsWay, $walkInBy, $hints, $guardianOnRecord, $owed, $holdsToEnter): Registrant {
            $person = $people[$registration->person_id] ?? throw new \LogicException('A registration names a person on file.');
            $standing = $attended[$registration->id];

            return new Registrant(
                $registration->publicId(),
                AttendeeSummary::of($person, $registration),
                $registration->state(),
                $asked ? ($version instanceof AgreementVersion && ! in_array($person->id, $notCurrent, true)) : null,
                $whole ? $registration->created_at : null,
                $registration->guest_count,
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
                new RegistrantCertifications(isset($holdsToEnter[$registration->person_id])),
                $event,
            );
        }, $registrations);
    }

    /**
     * Which of some people hold every certification required to enter, each counting now, by the reader
     * the onboarding tool's list of people keeps to: one statement, however many people are asked about.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, true> By the person's row key; one who lacks a certification is left out.
     */
    private function holdersToEnter(array $personKeys): array
    {
        if ($personKeys === []) {
            return [];
        }
        $holders = $this->holdings->holdersOfEveryRequiredToEnter()->whereIn('holder.id', $personKeys)->pluck('holder.id')->all();

        return array_fill_keys(array_map(intval(...), $holders), true);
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
        $notCurrent = $version instanceof AgreementVersion ? array_map(static fn (Person $person): int => $person->id, $this->checks->notCurrent($version, array_values($registered))) : [];

        return array_map(static function (EventCheckIn $checkIn) use ($registrations, $registered, $meetings, $version, $notCurrent): CheckInAnswer {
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
                $version === null ? null : ($version instanceof AgreementVersion && ! in_array($person->id, $notCurrent, true)),
                $checkIn->late,
                $checkIn->left_early,
                $checkIn->credential_type,
            );
        }, $checkIns);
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
     * The public ids of the integration keys that registered some registrations, read in one statement,
     * and none where no key registered any. A registration read before the column was there names no key.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @return array<int, string> By the key's row key.
     */
    private static function keysOf(array $registrations): array
    {
        $keys = array_values(array_unique(array_filter(array_map(static fn (Registration $registration): ?int => $registration->registered_by_integration_key_id, $registrations))));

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
