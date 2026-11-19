<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Agreements\Agreements;
use App\Contracts\Events\Teaching;
use App\Contracts\People\PersonAges;
use App\Contracts\People\Suspensions;
use App\Contracts\Permissions\ScopeSubjects;
use App\Contracts\RandomSource;
use App\Contracts\RateLimits\RefusedCredentialLimit;
use App\Contracts\SettingsReader;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Registrations\SignatureRequestDelivery;
use App\Enums\Registrations\SignatureRequestStatus;
use App\Models\Agreements\Agreement;
use App\Models\Agreements\AgreementSignature;
use App\Models\Agreements\AgreementVersion;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Models\Registrations\EventCheckIn;
use App\Models\Registrations\Registration;
use App\Models\Registrations\SignatureRequest;
use App\Services\Agreements\AgreementBook;
use App\Services\Agreements\AgreementSignatures;
use App\Services\Events\EventBook;
use App\Services\Events\EventDays;
use App\Services\Permissions\RoleHoldings;
use App\Support\Agreements\SignatureToRecord;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use App\Support\Registrations\MadeSignatureRequest;
use App\Support\Registrations\RegistrationSettings;
use App\Support\Registrations\WaitingCheckIn;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Log\LoggerInterface;

/**
 * Signature requests (docs/design.md AGR-6, MEM-22): the one place a request is made and signed through,
 * and where each stands, worked out each time and never stored ({@see statusesOf()}).
 *
 * An instructor's press, or an admin's who takes any class's attendance, makes a request for one person
 * who waits on the waiver at a class's check-in. At onboarding, an admin who records paper signatures by a
 * role makes one for a person to sign one agreement, with no check-in: a request made for a person, signed
 * at the place `onboarding`. A code's secret, 256 random bits, is shown once, in the
 * answer of the press alone, and kept only as a fingerprint, as an event walk-in code's is: its id alone
 * is no credential. A new code for the same check-in ends the one before it, by the rule of where a
 * request stands, with nothing stored.
 *
 * Signing locks the request, asks that it is `open`, and records the signature through the agreements
 * part's one path, naming the request, in one transaction: of two at once one signs and the other is
 * refused. The signature is announced as every signature is, and the check-in follows it.
 */
final readonly class SignatureRequests
{
    /** How many random bytes a code's secret has: 256 bits. */
    public const int SECRET_BYTES = 32;

    /** The age from which a person signs for themselves. */
    private const int ADULT_AGE = 18;

    /**
     * @param  ConnectionInterface  $database  The transaction a request is made and signed in.
     * @param  Teaching  $teaching  Whether its maker teaches the class.
     * @param  RoleHoldings  $holdings  Whether its maker takes every class's attendance by a role.
     * @param  Suspensions  $suspensions  Whether its maker is suspended.
     * @param  RegistrationChecks  $checks  The waiver an event asks, and who is current in it.
     * @param  CheckIns  $checkIns  Whether a person is current in the waiver an event asks.
     * @param  AgreementBook  $book  The agreements and their versions.
     * @param  Agreements  $agreements  Records the signature.
     * @param  RandomSource  $random  The secret.
     * @param  SettingsReader  $settings  How long a code is good for.
     * @param  RefusedCredentialLimit  $refused  Counts a wrong secret.
     * @param  EventDays  $days  The moment now.
     * @param  CursorPager  $pager  Pages a list.
     * @param  LoggerInterface  $log  The log.
     * @param  PersonAges  $ages  Whether the person is under 18, signed for by a parent or guardian.
     * @param  ScopeSubjects  $subjects  The request a link's token was issued for.
     * @param  AgreementSignatures  $signatures  Whether a person is current in each of some agreements, asked once.
     * @param  SentToPersonColumn  $columns  Whether a request names its person and agreement yet.
     */
    public function __construct(
        private ConnectionInterface $database,
        private Teaching $teaching,
        private RoleHoldings $holdings,
        private Suspensions $suspensions,
        private RegistrationChecks $checks,
        private CheckIns $checkIns,
        private AgreementBook $book,
        private Agreements $agreements,
        private RandomSource $random,
        private SettingsReader $settings,
        private RefusedCredentialLimit $refused,
        private EventDays $days,
        private CursorPager $pager,
        private LoggerInterface $log,
        private PersonAges $ages,
        private ScopeSubjects $subjects,
        private AgreementSignatures $signatures,
        private SentToPersonColumn $columns,
    ) {}

    /**
     * The fingerprint a code's secret is kept as.
     *
     * @param  string  $secret  The secret.
     */
    public static function fingerprint(#[\SensitiveParameter] string $secret): string
    {
        return hash('sha256', 'signatureRequestSecret:'.$secret);
    }

    /**
     * A request by its public id; null for none.
     *
     * @param  string  $publicId  Its public id.
     */
    public function find(string $publicId): ?SignatureRequest
    {
        return preg_match('/^[0-9A-Za-z]{22}$/', $publicId) === 1 ? SignatureRequest::query()->where('public_id', $publicId)->first() : null;
    }

    /**
     * The class a request is for: the event of its check-in; null for a request made for a person.
     *
     * @param  SignatureRequest  $request  The request.
     */
    public function eventOf(SignatureRequest $request): ?Event
    {
        if ($request->event_check_in_id === null) {
            return null;
        }

        return Event::query()->whereKey(EventCheckIn::query()->whereKey($request->event_check_in_id)->firstOrFail()->instructedEventKey())->firstOrFail();
    }

    /**
     * The person a request made for a person asks to sign, and the agreement: null for a check-in's.
     *
     * @param  SignatureRequest  $request  The request.
     * @return ?array{person: Person, agreement: Agreement}
     */
    public function subjectOf(SignatureRequest $request): ?array
    {
        if (! $request->isForPerson()) {
            return null;
        }

        return ['person' => Person::query()->whereKey($request->person_id)->firstOrFail(), 'agreement' => Agreement::query()->whereKey($request->agreement_id)->firstOrFail()];
    }

    /**
     * The person and the agreement a check-in's request is made for, once the request keeps them: the
     * person registered and the waiver the class asks now; nothing while the migration that adds them is
     * pending.
     *
     * @param  WaitingCheckIn  $waiting  The check-in, locked.
     * @return array<string, int>
     */
    public function checkInSubject(WaitingCheckIn $waiting): array
    {
        if (! $this->columns->subjectIsThere()) {
            return [];
        }
        $version = $this->checks->waiverVersion($waiting->event);
        if (! $version instanceof AgreementVersion) {
            throw new \LogicException('A person waits on the waiver only where the class asks one that is set up.');
        }

        return ['person_id' => $waiting->person->id, 'agreement_id' => $version->agreement_id];
    }

    /**
     * Make a code for a person who waits on the waiver, under the event's lock ({@see waitingUnderLock()}).
     *
     * @param  EventCheckIn  $checkIn  The check-in the path names.
     * @param  Person  $by  The instructor or admin who pressed.
     * @return MadeSignatureRequest|Refusal A refusal as {@see waitingUnderLock()} gives one.
     */
    public function makeCode(EventCheckIn $checkIn, Person $by): MadeSignatureRequest|Refusal
    {
        return $this->database->transaction(function () use ($checkIn, $by): MadeSignatureRequest|Refusal {
            $waiting = $this->waitingUnderLock($checkIn, $by);
            if ($waiting instanceof Refusal) {
                return $waiting;
            }
            $now = CarbonImmutable::instance($this->days->now());
            $secret = rtrim(strtr(base64_encode($this->random->bytes(self::SECRET_BYTES)), '+/', '-_'), '=');
            $request = new SignatureRequest([
                'event_check_in_id' => $waiting->checkIn->id,
                ...$this->checkInSubject($waiting),
                'delivery' => SignatureRequestDelivery::Code,
                'made_by_person_id' => $by->id,
                'secret_fingerprint' => self::fingerprint($secret),
                'sent_to_address' => null,
                'address_typed' => false,
                'expires_at' => $now->addSeconds(max(RegistrationSettings::LEAST_SIGNATURE_REQUEST_CODE_SECONDS, $this->settings->integer(RegistrationSettings::SIGNATURE_REQUEST_CODE_SECONDS))),
            ]);
            $request->save();
            $this->log->info('A signature request was made', ['signatureRequestId' => $request->public_id, 'eventCheckInId' => $waiting->checkIn->public_id, 'eventId' => $waiting->event->public_id]);

            return new MadeSignatureRequest($request, $secret);
        });
    }

    /**
     * A check-in that still waits on the waiver, for a request to be made for it, under the event's lock,
     * taken as a check-in takes it: the event for share, then the registration and the check-in for
     * update. Its maker is asked again to teach the class or to take every class's attendance, and the
     * class to be neither canceled nor submitted, the registration to be confirmed, today to be the day of
     * the check-in's meeting, and the person to wait on the waiver still. Called inside the transaction the
     * request is made in.
     *
     * @param  EventCheckIn  $checkIn  The check-in the path names.
     * @param  Person  $by  The instructor or admin who pressed.
     * @return WaitingCheckIn|Refusal A refusal: `notFound` for a maker who no longer may, as the permission
     *                                step answers one; `eventCanceled`; `attendanceSubmitted`;
     *                                `registrationNotValid` for a registration not confirmed;
     *                                `agreementNeeded` for a waiver not set up; `notWaiting` for a person
     *                                checked in, a meeting on another day than today, or an event that
     *                                asks no waiver.
     */
    public function waitingUnderLock(EventCheckIn $checkIn, Person $by): WaitingCheckIn|Refusal
    {
        $event = CheckIns::lockedEvent($checkIn->instructedEventKey());
        $registration = Registration::query()->whereKey($checkIn->event_registration_id)->lockForUpdate()->firstOrFail();
        $stored = EventCheckIn::query()->whereKey($checkIn->id)->lockForUpdate()->first();
        if ($stored === null || ! $this->mayTake($by->id, $event->id)) {
            return StandardRefusals::notFound();
        }
        if ($event->canceled_at !== null) {
            return EventBook::canceled();
        }
        if ($event->attendance_submitted_at !== null) {
            return new Refusal(RefusalCode::AttendanceSubmitted, 'Attendance for this class is submitted, so nobody more signs the waiver at its check-in.', 'The event\'s attendance is submitted.');
        }
        $unconfirmed = CheckIns::unconfirmed($registration);
        if ($unconfirmed !== null) {
            return $unconfirmed;
        }
        $person = Person::query()->whereKey($registration->person_id)->firstOrFail();
        $version = $this->checks->waiverVersion($event);
        if ($version instanceof Refusal) {
            return $version;
        }
        $meeting = EventMeeting::query()->whereKey($stored->event_meeting_id)->firstOrFail();
        if ($version === null || $stored->checked_in_at !== null || ! $this->onTheMeetingsDay($meeting) || $this->checkIns->waiverCurrent($event, $person) !== false) {
            return new Refusal(RefusalCode::NotWaiting, "{$person->display_name} isn't waiting on the waiver.", 'The check-in is not waiting on the waiver: it is checked in, or the event asks none.');
        }

        return new WaitingCheckIn($event, $stored, $person);
    }

    /**
     * Make a code for a person to sign an agreement at onboarding, with no check-in, under the locks of
     * {@see personUnderLock()}.
     *
     * @param  Person  $person  The person the path names.
     * @param  Agreement  $agreement  The agreement to sign.
     * @param  Person  $by  The admin who pressed.
     * @return MadeSignatureRequest|Refusal A refusal as {@see personUnderLock()} gives one.
     */
    public function makePersonCode(Person $person, Agreement $agreement, Person $by): MadeSignatureRequest|Refusal
    {
        return $this->database->transaction(function () use ($person, $agreement, $by): MadeSignatureRequest|Refusal {
            $refused = $this->personUnderLock($person, $agreement, $by);
            if ($refused !== null) {
                return $refused;
            }
            $now = CarbonImmutable::instance($this->days->now());
            $secret = rtrim(strtr(base64_encode($this->random->bytes(self::SECRET_BYTES)), '+/', '-_'), '=');
            $request = new SignatureRequest([
                'event_check_in_id' => null,
                'person_id' => $person->id,
                'agreement_id' => $agreement->id,
                'delivery' => SignatureRequestDelivery::Code,
                'made_by_person_id' => $by->id,
                'secret_fingerprint' => self::fingerprint($secret),
                'sent_to_address' => null,
                'address_typed' => false,
                'expires_at' => $now->addSeconds(max(RegistrationSettings::LEAST_SIGNATURE_REQUEST_CODE_SECONDS, $this->settings->integer(RegistrationSettings::SIGNATURE_REQUEST_CODE_SECONDS))),
            ]);
            $request->save();
            $this->log->info('A signature request was made for a person', ['signatureRequestId' => $request->public_id, 'personId' => $person->public_id, 'agreementId' => $agreement->public_id]);

            return new MadeSignatureRequest($request, $secret);
        });
    }

    /**
     * Why no request may be made for a person to sign an agreement now, if none may, asked holding the
     * person's row and the maker's for update, the lower key first, so that two presses for one person, or
     * by one maker, are taken one after the other. Called inside the transaction the request is made in.
     *
     * @param  Person  $person  The person the path names.
     * @param  Agreement  $agreement  The agreement to sign.
     * @param  Person  $by  The admin who pressed.
     * @return ?Refusal `notFound` for a person merged away, or a maker suspended or no longer holding
     *                  `members.agreement.recordPaper` by a role, as the permission step answers one;
     *                  `guardianNeeded` for a person under 18; `alreadySigned` for a person current in it.
     */
    public function personUnderLock(Person $person, Agreement $agreement, Person $by): ?Refusal
    {
        $held = Person::query()->whereKey(array_values(array_unique([$person->id, $by->id])))->orderBy('id')->lockForUpdate()->get()->keyBy('id')->all();
        $stored = $held[$person->id] ?? null;
        $now = CarbonImmutable::instance($this->days->now());
        if ($stored === null || $stored->isMerged() || ! isset($held[$by->id]) || $held[$by->id]->isMerged() || $this->makersWhoMayRecord([$by->id], $now) === []) {
            return StandardRefusals::notFound();
        }
        $age = $this->ages->age($stored);
        if ($age !== null && $age < self::ADULT_AGE) {
            return new Refusal(RefusalCode::GuardianNeeded, "{$stored->display_name} is under 18, so a guardian signs for them. Record the guardian's signature on paper.", 'A person under 18 is signed for by a guardian, recorded on paper; no signature request is made for them.');
        }
        if ($this->agreements->isCurrent($stored, $agreement, $now)) {
            return new Refusal(RefusalCode::AlreadySigned, "{$stored->display_name} has signed this already.", 'The person is current in the agreement.');
        }

        return null;
    }

    /**
     * Whether a secret is a code's own: true, or the refusal `notFound`, exactly as for a request that does
     * not exist, once the wrong secret is counted against the caller's address; `overLimit` once the
     * address is past its number of refused credentials. A request with no code, an email's, has no secret
     * of its own here, so every secret sent for it is wrong.
     *
     * @param  SignatureRequest  $request  The request its path names.
     * @param  string  $secret  The secret sent.
     * @param  string  $callerAddress  The caller's address.
     */
    public function proven(SignatureRequest $request, #[\SensitiveParameter] string $secret, string $callerAddress): true|Refusal
    {
        if ($request->secret_fingerprint !== null && hash_equals($request->secret_fingerprint, self::fingerprint($secret))) {
            return true;
        }
        $over = $this->refused->refusedCredential($callerAddress);

        return $over === null ? StandardRefusals::notFound() : StandardRefusals::overLimit();
    }

    /**
     * Whether a caller who sent no secret holds the emailed link of this very request (SEC-32): true where
     * the caller's token carries the scope `signatureRequestLink` and was issued for this request; the
     * refusal `notFound`, exactly as for a request that does not exist and counted as nothing, for a token
     * of that scope issued for another request or whose link no longer works; null for a caller whose token
     * carries no such scope, whom the operation asks its own way.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  SignatureRequest  $request  The request its path names.
     */
    public function provenByLink(Caller $caller, SignatureRequest $request): true|Refusal|null
    {
        if (! in_array(TokenScope::SignatureRequestLink, $caller->scopes, true)) {
            return null;
        }
        $subject = $this->subjects->subjectOf($caller);

        return $subject instanceof SignatureRequest && $subject->id === $request->id ? true : StandardRefusals::notFound();
    }

    /**
     * Sign the waiver through a request, its secret proven, in one transaction: the request locked, asked
     * to be `open`, and the signature recorded for its person at the check-in, naming the request. The
     * name is taken as typed, and for a person under 18 it is a parent's or guardian's.
     *
     * @param  SignatureRequest  $request  The request.
     * @param  string  $agreementKey  The key of the agreement signed.
     * @param  int  $versionNumber  The version read and signed.
     * @param  string  $nameAsSigned  The name as typed.
     * @return SignatureRequest|Refusal A refusal: `signatureRequestRefused` for a request that is not
     *                                  open; `unknownReference` naming `agreementKey` or `versionNumber`
     *                                  for an agreement that is not the one the request asks, or a
     *                                  version not on file; `versionNotCurrent`. A person under 18
     *                                  is signed for by a parent or guardian in the name typed, marked
     *                                  as by a guardian not on record, and never refused for it.
     */
    public function sign(SignatureRequest $request, string $agreementKey, int $versionNumber, string $nameAsSigned): SignatureRequest|Refusal
    {
        return $this->database->transaction(function () use ($request, $agreementKey, $versionNumber, $nameAsSigned): SignatureRequest|Refusal {
            $locked = SignatureRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            if ($this->statusesOf([$locked])[$locked->id] !== SignatureRequestStatus::Open) {
                return self::refused();
            }
            if ($locked->isForPerson()) {
                return $this->signForPerson($locked, $agreementKey, $versionNumber, $nameAsSigned);
            }
            $checkIn = EventCheckIn::query()->whereKey($locked->event_check_in_id)->firstOrFail();
            $event = $this->eventOf($locked) ?? throw new \LogicException('A check-in\'s request has a class.');
            $person = Person::query()->whereKey(Registration::query()->whereKey($checkIn->event_registration_id)->value('person_id'))->firstOrFail();
            $waiver = $this->checks->waiverVersion($event);
            if (! $waiver instanceof AgreementVersion) {
                return self::refused();
            }
            $agreement = $this->book->find($agreementKey);
            if ($agreement === null || $agreement->id !== $waiver->agreement_id) {
                return new Refusal(RefusalCode::UnknownReference, 'That is not the agreement this asks you to sign.', 'agreementKey is not the key of the waiver the request asks.', ['agreementKey' => 'Not the agreement this request asks.']);
            }
            $version = $this->book->findVersion($agreement, $versionNumber);
            if ($version === null) {
                return new Refusal(RefusalCode::UnknownReference, 'That agreement has no version with that number.', 'versionNumber names no version of the agreement.', ['versionNumber' => 'The agreement has no such version.']);
            }
            // A person under 18 is signed for by a parent or guardian, in the name typed, with no guardian on record named.
            $age = $this->ages->age($person);
            $signed = $this->agreements->record(new SignatureToRecord($version, $person, $nameAsSigned, AgreementSigningPlace::CheckIn, signatureRequestKey: $locked->id, guardianNotOnRecord: $age !== null && $age < self::ADULT_AGE));
            if ($signed instanceof Refusal) {
                return $signed;
            }
            $this->log->info('The waiver was signed through a signature request', ['signatureRequestId' => $locked->public_id, 'signatureId' => $signed->public_id]);

            return $locked;
        });
    }

    /**
     * Sign a request made for a person, locked and open, inside the transaction of {@see sign()}: in its own
     * agreement, at its current version, at the place `onboarding`, naming the request, by the person
     * themselves and never as a guardian.
     *
     * @param  SignatureRequest  $locked  The request, locked.
     * @param  string  $agreementKey  The key of the agreement signed.
     * @param  int  $versionNumber  The version read and signed.
     * @param  string  $nameAsSigned  The name as typed.
     * @return SignatureRequest|Refusal A refusal as {@see sign()} gives one.
     */
    private function signForPerson(SignatureRequest $locked, string $agreementKey, int $versionNumber, string $nameAsSigned): SignatureRequest|Refusal
    {
        ['person' => $person, 'agreement' => $own] = $this->subjectOf($locked) ?? throw new \LogicException('A request made for a person names one.');
        $agreement = $this->book->find($agreementKey);
        if ($agreement === null || $agreement->id !== $own->id) {
            return new Refusal(RefusalCode::UnknownReference, 'That is not the agreement this asks you to sign.', 'agreementKey is not the key of the agreement the request asks.', ['agreementKey' => 'Not the agreement this request asks.']);
        }
        $version = $this->book->findVersion($agreement, $versionNumber);
        if ($version === null) {
            return new Refusal(RefusalCode::UnknownReference, 'That agreement has no version with that number.', 'versionNumber names no version of the agreement.', ['versionNumber' => 'The agreement has no such version.']);
        }
        $signed = $this->agreements->record(new SignatureToRecord($version, $person, $nameAsSigned, AgreementSigningPlace::Onboarding, signatureRequestKey: $locked->id));
        if ($signed instanceof Refusal) {
            return $signed;
        }
        $this->log->info('An agreement was signed through a signature request made for a person', ['signatureRequestId' => $locked->public_id, 'signatureId' => $signed->public_id]);

        return $locked;
    }

    /**
     * The refusal of a request that does not let a person sign, one answer whatever the cause.
     */
    public static function refused(): Refusal
    {
        return new Refusal(RefusalCode::SignatureRequestRefused, 'This no longer works. Ask your instructor for a new code.', 'The signature request is not open.');
    }

    /**
     * One page of an event's requests, newest first.
     *
     * @param  Event  $event  The event.
     * @param  PageRequest  $page  The page.
     * @return Page<SignatureRequest>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(Event $event, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = SignatureRequest::query()
            ->whereIn('event_check_in_id', EventCheckIn::query()->whereIn('event_registration_id', Registration::query()->where('event_id', $event->id)->select('id'))->select('id'))
            ->orderByDesc('id');

        /** @var Page<SignatureRequest>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * One page of the requests made for a person, never a class's, newest first.
     *
     * @param  Person  $person  The person.
     * @param  PageRequest  $page  The page.
     * @return Page<SignatureRequest>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function pageOfPerson(Person $person, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = SignatureRequest::query()->where('person_id', $person->id)->whereNull('event_check_in_id')->orderByDesc('id');

        /** @var Page<SignatureRequest>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * The signatures given through some requests, by the requests' row keys, in one statement.
     *
     * @param  list<SignatureRequest>  $requests  The requests.
     * @return array<int, AgreementSignature>
     */
    public function signaturesOf(array $requests): array
    {
        if ($requests === []) {
            return [];
        }
        $signatures = [];
        foreach (AgreementSignature::query()->whereIn('signature_request_id', array_map(static fn (SignatureRequest $request): int => $request->id, $requests))->orderBy('id')->get() as $signature) {
            $signatures[(int) $signature->signature_request_id] ??= $signature;
        }

        return $signatures;
    }

    /**
     * Where each of some requests stands now, by the first that fits, in a fixed number of statements for
     * each event and each maker of a check-in's request, and for each person of a request made for a
     * person. A check-in's request:
     *
     * - `signed`: a signature names it;
     * - `open`: it has not run out; today, in the organization's days, is the day of its check-in's
     *   meeting, so it ends with that day whatever its link has left; its registration is confirmed; its
     *   check-in still waits, not checked in and its person not current in the waiver the event asks; the
     *   event is neither canceled nor submitted; its maker is not suspended
     *   and still teaches the class or takes every class's attendance by a role; and, for a code, it is the
     *   newest code of its check-in;
     * - `ended`: otherwise.
     *
     * A request made for a person, at onboarding:
     *
     * - `signed`: a signature names it;
     * - `open`: it has not run out; its person is 18 or over, not merged away, and not current in its
     *   agreement; its maker is not suspended and holds `members.agreement.recordPaper` by a role now; and,
     *   for a code, it is the newest code for that person and agreement among the requests made for a
     *   person;
     * - `ended`: otherwise. No day rule.
     *
     * @param  list<SignatureRequest>  $requests  The requests.
     * @return array<int, SignatureRequestStatus> By the requests' row keys.
     */
    public function statusesOf(array $requests): array
    {
        if ($requests === []) {
            return [];
        }
        $forPeople = array_values(array_filter($requests, static fn (SignatureRequest $request): bool => $request->isForPerson()));
        $ofCheckIns = array_values(array_filter($requests, static fn (SignatureRequest $request): bool => ! $request->isForPerson()));

        return $this->statusesOfPeople($forPeople) + $this->statusesOfCheckIns($ofCheckIns);
    }

    /**
     * Where each of some requests made for a person stands now, as {@see statusesOf()} says.
     *
     * @param  list<SignatureRequest>  $requests  The requests, each made for a person.
     * @return array<int, SignatureRequestStatus> By the requests' row keys.
     */
    private function statusesOfPeople(array $requests): array
    {
        if ($requests === []) {
            return [];
        }
        $now = CarbonImmutable::instance($this->days->now());
        $signed = $this->signaturesOf($requests);
        $people = Person::query()->whereKey(array_values(array_unique(array_map(static fn (SignatureRequest $request): int => $request->person_id, $requests))))->get()->keyBy('id')->all();
        $agreements = Agreement::query()->whereKey(array_values(array_unique(array_map(static fn (SignatureRequest $request): int => $request->agreement_id, $requests))))->get()->keyBy('id')->all();
        // Asked once for each person, of every agreement their requests ask: a person's page is one person.
        $current = [];
        foreach ($people as $person) {
            $theirs = [];
            foreach ($requests as $request) {
                if ($request->person_id === $person->id && isset($agreements[$request->agreement_id])) {
                    $theirs[$request->agreement_id] = $agreements[$request->agreement_id];
                }
            }
            foreach ($this->signatures->currentIn($person, array_values($theirs), $now) as $agreementKey => $isCurrent) {
                $current[$agreementKey][$person->id] = $isCurrent;
            }
        }
        $newest = [];
        foreach (SignatureRequest::query()->whereNull('event_check_in_id')->whereIn('person_id', array_keys($people))->where('delivery', SignatureRequestDelivery::Code->value)->selectRaw('person_id, agreement_id, max(id) as newest')->groupBy('person_id', 'agreement_id')->toBase()->get() as $row) {
            $newest[(int) $row->person_id.':'.(int) $row->agreement_id] = (int) $row->newest;
        }
        $mayRecord = $this->makersWhoMayRecord(array_values(array_unique(array_map(static fn (SignatureRequest $request): int => $request->made_by_person_id, $requests))), $now);

        $statuses = [];
        foreach ($requests as $request) {
            $person = $people[$request->person_id] ?? null;
            $age = $person === null ? null : $this->ages->age($person);
            $statuses[$request->id] = match (true) {
                isset($signed[$request->id]) => SignatureRequestStatus::Signed,
                $person !== null
                    && $request->expires_at > $now
                    && ! $person->isMerged()
                    && ($age === null || $age >= self::ADULT_AGE)
                    && ($current[$request->agreement_id][$person->id] ?? false) === false
                    && isset($mayRecord[$request->made_by_person_id])
                    && ($request->delivery !== SignatureRequestDelivery::Code || ($newest[$request->person_id.':'.$request->agreement_id] ?? null) === $request->id) => SignatureRequestStatus::Open,
                default => SignatureRequestStatus::Ended,
            };
        }

        return $statuses;
    }

    /**
     * Where each of some check-ins' requests stands now, as {@see statusesOf()} says.
     *
     * @param  list<SignatureRequest>  $requests  The requests, each a check-in's.
     * @return array<int, SignatureRequestStatus> By the requests' row keys.
     */
    private function statusesOfCheckIns(array $requests): array
    {
        if ($requests === []) {
            return [];
        }
        $now = CarbonImmutable::instance($this->days->now());
        $signed = $this->signaturesOf($requests);
        $checkInKeys = array_values(array_unique(array_map(static fn (SignatureRequest $request): int => (int) $request->event_check_in_id, $requests)));
        $checkIns = EventCheckIn::query()->whereKey($checkInKeys)->get()->keyBy('id')->all();
        $meetings = EventMeeting::query()->whereKey(array_values(array_unique(array_map(static fn (EventCheckIn $checkIn): int => $checkIn->event_meeting_id, $checkIns))))->get()->keyBy('id')->all();
        $registrations = Registration::query()->whereKey(array_values(array_unique(array_map(static fn (EventCheckIn $checkIn): int => $checkIn->event_registration_id, $checkIns))))->get()->keyBy('id')->all();
        $events = Event::query()->whereKey(array_values(array_unique(array_map(static fn (Registration $registration): int => $registration->event_id, $registrations))))->get()->keyBy('id')->all();
        $waiting = $this->waitingOf($checkIns, $registrations, $events);
        $newest = [];
        foreach (SignatureRequest::query()->whereIn('event_check_in_id', $checkInKeys)->where('delivery', SignatureRequestDelivery::Code->value)->selectRaw('event_check_in_id, max(id) as newest')->groupBy('event_check_in_id')->toBase()->get() as $row) {
            $newest[(int) $row->event_check_in_id] = (int) $row->newest;
        }
        $makerKeys = array_values(array_unique(array_map(static fn (SignatureRequest $request): int => $request->made_by_person_id, $requests)));
        $mayTake = $this->makersWhoMayTake($makerKeys, array_keys($events), $now);

        $statuses = [];
        foreach ($requests as $request) {
            $checkInKey = (int) $request->event_check_in_id;
            $checkIn = $checkIns[$checkInKey] ?? null;
            $registration = $checkIn === null ? null : ($registrations[$checkIn->event_registration_id] ?? null);
            $event = $registration === null ? null : ($events[$registration->event_id] ?? null);
            $meeting = $checkIn === null ? null : ($meetings[$checkIn->event_meeting_id] ?? null);
            $statuses[$request->id] = match (true) {
                isset($signed[$request->id]) => SignatureRequestStatus::Signed,
                $event !== null
                    && $meeting !== null
                    && $request->expires_at > $now
                    && CheckIns::unconfirmed($registration) === null
                    && $this->days->dayOf($now) === $this->days->dayOf($meeting->starts_at)
                    && isset($waiting[$checkInKey])
                    && $event->canceled_at === null
                    && $event->attendance_submitted_at === null
                    && isset($mayTake[$event->id.':'.$request->made_by_person_id])
                    && ($request->delivery !== SignatureRequestDelivery::Code || ($newest[$checkInKey] ?? null) === $request->id) => SignatureRequestStatus::Open,
                default => SignatureRequestStatus::Ended,
            };
        }

        return $statuses;
    }

    /**
     * Whether today, in the organization's days, is the day a meeting starts on: the one day a request for
     * a check-in at it is made and stays open.
     *
     * @param  EventMeeting  $meeting  The check-in's meeting.
     */
    private function onTheMeetingsDay(EventMeeting $meeting): bool
    {
        return $this->days->dayOf($this->days->now()) === $this->days->dayOf($meeting->starts_at);
    }

    /**
     * Whether a person may make a request for a class now: they teach it, or a role gives them every
     * class's attendance, as {@see makersWhoMayTake()} asks it.
     *
     * @param  int  $personKey  The person's row key.
     * @param  int  $eventKey  The event's row key.
     */
    private function mayTake(int $personKey, int $eventKey): bool
    {
        return isset($this->makersWhoMayTake([$personKey], [$eventKey], CarbonImmutable::instance($this->days->now()))[$eventKey.':'.$personKey]);
    }

    /**
     * The makers who still may let a person sign at each of some classes: not suspended, and teaching the
     * class or holding `events.attendance.take` for every class by a role.
     *
     * @param  list<int>  $makerKeys  The makers' row keys.
     * @param  list<int>  $eventKeys  The events' row keys.
     * @param  CarbonImmutable  $now  The moment asked about.
     * @return array<string, true> By `eventKey:makerKey`.
     */
    private function makersWhoMayTake(array $makerKeys, array $eventKeys, CarbonImmutable $now): array
    {
        $suspended = array_fill_keys($this->suspensions->suspendedAt($makerKeys, $now), true);
        $may = [];
        foreach ($makerKeys as $makerKey) {
            if (isset($suspended[$makerKey])) {
                continue;
            }
            $everywhere = $this->holdings->of($makerKey)->gives(Permission::EventsAttendanceTake);
            foreach ($everywhere ? $eventKeys : $this->teaching->taughtOf($makerKey, $eventKeys) as $eventKey) {
                $may[$eventKey.':'.$makerKey] = true;
            }
        }

        return $may;
    }

    /**
     * The makers who still may let a person sign at onboarding: not suspended, and holding
     * `members.agreement.recordPaper` for everyone by a role, read once for all of them, whatever their
     * number.
     *
     * @param  list<int>  $makerKeys  The makers' row keys.
     * @param  CarbonImmutable  $now  The moment asked about.
     * @return array<int, true> By the makers' row keys.
     */
    private function makersWhoMayRecord(array $makerKeys, CarbonImmutable $now): array
    {
        $suspended = array_fill_keys($this->suspensions->suspendedAt($makerKeys, $now), true);
        $everywhere = [];
        foreach ($this->holdings->holders(Permission::MembersAgreementRecordPaper) as $holding) {
            if ($holding->limitedTo === []) {
                $everywhere[$holding->person->id] = true;
            }
        }
        $may = [];
        foreach ($makerKeys as $makerKey) {
            if (! isset($suspended[$makerKey]) && isset($everywhere[$makerKey])) {
                $may[$makerKey] = true;
            }
        }

        return $may;
    }

    /**
     * Which of some check-ins still wait on the waiver: not checked in, and their person not current in
     * the waiver their event asks, asked once for each event.
     *
     * @param  array<int, EventCheckIn>  $checkIns  The check-ins, by their row keys.
     * @param  array<int, Registration>  $registrations  Their registrations, by their row keys.
     * @param  array<int, Event>  $events  Their events, by their row keys.
     * @return array<int, true> By the check-ins' row keys.
     */
    private function waitingOf(array $checkIns, array $registrations, array $events): array
    {
        $unsigned = [];
        $byEvent = [];
        foreach ($checkIns as $checkIn) {
            $registration = $registrations[$checkIn->event_registration_id] ?? null;
            if ($checkIn->checked_in_at === null && $registration !== null) {
                $byEvent[$registration->event_id][] = $checkIn;
            }
        }
        $people = Person::query()->whereKey(array_values(array_unique(array_map(static fn (Registration $registration): int => $registration->person_id, $registrations))))->get()->keyBy('id')->all();
        $waiting = [];
        foreach ($byEvent as $eventKey => $theirs) {
            $version = isset($events[$eventKey]) ? $this->checks->waiverVersion($events[$eventKey]) : null;
            if (! $version instanceof AgreementVersion) {
                continue;
            }
            $ofPeople = [];
            foreach ($theirs as $checkIn) {
                $person = $people[$registrations[$checkIn->event_registration_id]->person_id] ?? null;
                if ($person !== null) {
                    $ofPeople[$person->id] = $person;
                }
            }
            foreach ($this->checks->notCurrent($version, array_values($ofPeople)) as $person) {
                $unsigned[$eventKey][$person->id] = true;
            }
            foreach ($theirs as $checkIn) {
                if (isset($unsigned[$eventKey][$registrations[$checkIn->event_registration_id]->person_id])) {
                    $waiting[$checkIn->id] = true;
                }
            }
        }

        return $waiting;
    }
}
