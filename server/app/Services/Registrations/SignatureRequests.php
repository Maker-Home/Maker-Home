<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Agreements\AgreementRepository;
use App\Contracts\Authorizer;
use App\Contracts\Events\Teaching;
use App\Contracts\People\Minors;
use App\Contracts\People\SuspensionRepository;
use App\Contracts\Permissions\KeyOperationAuthorization;
use App\Contracts\Permissions\ScopeSubjectResolver;
use App\Contracts\RandomSource;
use App\Contracts\RateLimits\FailureLimit;
use App\Contracts\SettingsReader;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Agreements\AgreementSigner;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\Registrations\SignatureRequestDelivery;
use App\Enums\Registrations\SignatureRequestStatus;
use App\Models\Agreements\AgreementSignature;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\Registrations\EventCheckIn;
use App\Models\Registrations\Registration;
use App\Models\Registrations\SignatureRequest;
use App\Services\Agreements\AgreementDocuments;
use App\Services\Agreements\AgreementSignatures;
use App\Services\Events\EventDays;
use App\Services\Events\EventRepository;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Permissions\RoleGrantReader;
use App\Support\ActedBy;
use App\Support\Agreements\RecordSignatureRequest;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\Registrations\MadeSignatureRequest;
use App\Support\Registrations\RegistrationSettings;
use App\Support\Registrations\WaitingCheckIn;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Log\LoggerInterface;

/**
 * Signature requests (docs/design.md AGR-6, MEM-22): the one place a request is made and signed through,
 * and where each stands, worked out each time and never stored ({@see statusesOf()}).
 *
 * An instructor's press, an admin's who checks people in to any class, or a key's that holds the class's
 * check-in, a check-in tablet's among them, makes a request for one person who waits at a class's check-in,
 * asking one document they still sign: an agreement its place requires, or one the class's course asks (CNT-7). At onboarding, an admin who records paper signatures by a
 * role makes one for a person to sign one agreement, with no check-in: a request made for a person, signed
 * at the place `onboarding`. A check-in tablet, pointed at a class or not, makes one too, with no check-in, from a
 * badge or a class pass shown to it ({@see HardwareSignatureRequests}): a request made for a person, which keeps
 * the type of credential shown and is signed at the place `checkInTablet`. A code's secret, 256 random bits, is shown once, in the
 * answer of the press alone, and kept only as a fingerprint, as an event walk-in code's is: its id alone
 * is no credential. A new code for the same check-in ends the one before it, by the rule of where a
 * request stands, with nothing stored.
 *
 * Signing locks the request, asks that it is `open`, and records one part of the signature through the
 * agreements part's one path, naming the request, in one transaction: of two at once one signs and the
 * other is refused or waits its turn. A person under 18 is current once both their own part and a parent's
 * or guardian's are signed (AGR-8), so one request takes the two, one after the other, and stays `open`
 * until its person is current. Each signature is announced as every signature is, and the check-in
 * follows the person becoming current, never the first part.
 */
final readonly class SignatureRequests
{
    /** How many random bytes a code's secret has: 256 bits. */
    public const int SECRET_BYTES = 32;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a request is made and signed in. Its default connection is asked at each call.
     * @param  Teaching  $teaching  Whether its maker teaches the class.
     * @param  RoleGrantReader  $grants  Whether its maker checks people in to every class by a role.
     * @param  SuspensionRepository  $suspensions  Whether its maker is suspended.
     * @param  RegistrationChecks  $checks  What an event asks to be signed, and who is current in it.
     * @param  AgreementDocuments  $repository  The agreements and their versions.
     * @param  AgreementRepository  $agreements  Records the signature.
     * @param  RandomSource  $random  The secret.
     * @param  SettingsReader  $settings  How long a code is good for.
     * @param  FailureLimit  $failures  Records a wrong secret.
     * @param  EventDays  $days  The moment now.
     * @param  CursorPager  $pager  Pages a list.
     * @param  LoggerInterface  $log  The log.
     * @param  Minors  $minors  Whether the person is under 18, so a parent or guardian signs too, and whether any age is on record.
     * @param  ScopeSubjectResolver  $subjects  The request a link's token was issued for.
     * @param  AgreementSignatures  $signatures  Whether a person is current in each of some agreements, asked once.
     * @param  SentToPersonColumn  $columns  Whether a request names its person and agreement yet.
     * @param  Authorizer  $permissions  Whether a key that made a request still may let a person sign.
     * @param  KeyColumns  $keyColumns  Writes who did it, the integration key's column once it is there.
     * @param  KeyOperationAuthorization  $keysMay  Whether each of the keys that made some requests still may let a person sign, asked at once.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private Teaching $teaching,
        private RoleGrantReader $grants,
        private SuspensionRepository $suspensions,
        private RegistrationChecks $checks,
        private AgreementDocuments $repository,
        private AgreementRepository $agreements,
        private RandomSource $random,
        private SettingsReader $settings,
        private FailureLimit $failures,
        private EventDays $days,
        private CursorPager $pager,
        private LoggerInterface $log,
        private Minors $minors,
        private ScopeSubjectResolver $subjects,
        private AgreementSignatures $signatures,
        private SentToPersonColumn $columns,
        private Authorizer $permissions,
        private KeyColumns $keyColumns,
        private KeyOperationAuthorization $keysMay,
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
     * @return ?array{person: Person, agreement: Document}
     */
    public function subjectOf(SignatureRequest $request): ?array
    {
        if (! $request->isForPerson()) {
            return null;
        }

        return ['person' => Person::query()->whereKey($request->person_id)->firstOrFail(), 'agreement' => Document::query()->whereKey($request->document_id)->firstOrFail()];
    }

    /**
     * The person and the agreement a check-in's request is made for, once the request keeps them: the
     * person registered and the one document the request asks; nothing while the migration that adds them is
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

        return ['person_id' => $waiting->person->id, 'document_id' => $waiting->document->id];
    }

    /**
     * Make a code for a person who waits on what their class asks to be signed, under the event's lock
     * ({@see waitingUnderLock()}).
     *
     * @param  EventCheckIn  $checkIn  The check-in the path names.
     * @param  ActedBy  $by  The instructor or admin who pressed, or the integration key that called.
     * @param  ?string  $documentId  The id of the document the request asks, one still to sign; null for the first that is.
     * @return MadeSignatureRequest|Refusal A refusal as {@see waitingUnderLock()} gives one.
     */
    public function makeCode(EventCheckIn $checkIn, ActedBy $by, ?string $documentId = null): MadeSignatureRequest|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($checkIn, $by, $documentId): MadeSignatureRequest|Refusal {
            $waiting = $this->waitingUnderLock($checkIn, $by, $documentId);
            if ($waiting instanceof Refusal) {
                return $waiting;
            }
            $now = CarbonImmutable::instance($this->days->now());
            $secret = rtrim(strtr(base64_encode($this->random->bytes(self::SECRET_BYTES)), '+/', '-_'), '=');
            $request = new SignatureRequest([
                'event_check_in_id' => $waiting->checkIn->id,
                ...$this->checkInSubject($waiting),
                'delivery' => SignatureRequestDelivery::Code,
                ...$this->keyColumns->columns($by, 'signature_requests', 'made'),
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
     * A check-in that still waits on what its class asks to be signed, for a request to be made for it, under
     * the event's lock, taken as a check-in takes it: the event for share, then the registration and the
     * check-in for update. Its maker is asked again to teach the class or to check people in to every class, a
     * key to hold the class's check-in as its permissions and its maker give it now, and the
     * class to be neither canceled nor submitted, the registration to be confirmed, today to be the day of
     * the check-in's meeting, and the person to wait still. A request asks one document (CNT-7): the one named,
     * which must be one the check-in waits on; where none is named, the first it waits on, in the class's
     * order. Called inside the transaction the request is made in.
     *
     * @param  EventCheckIn  $checkIn  The check-in the path names.
     * @param  ActedBy  $by  The instructor or admin who pressed, or the integration key that called.
     * @param  ?string  $documentId  The id of the document the request asks; null to take the first the check-in waits on.
     * @return WaitingCheckIn|Refusal A refusal: `permissionMissing` at the records naming
     *                                `events.checkInSignatureRequest.create` for a maker who no longer may, as
     *                                the permission step answers one, which the operation marks; `notFound`
     *                                for a check-in gone; `eventCanceled`; `attendanceSubmitted`;
     *                                `registrationNotValid` for a registration not confirmed;
     *                                `notWaiting` for a person
     *                                checked in, a meeting on another day than today, or a person current
     *                                in everything the class asks; `unknownReference` naming `documentId`
     *                                for a document the check-in does not wait on.
     */
    public function waitingUnderLock(EventCheckIn $checkIn, ActedBy $by, ?string $documentId = null): WaitingCheckIn|Refusal
    {
        $event = CheckIns::lockedEvent($checkIn->instructedEventKey());
        $registration = Registration::query()->whereKey($checkIn->event_registration_id)->lockForUpdate()->firstOrFail();
        $stored = EventCheckIn::query()->whereKey($checkIn->id)->lockForUpdate()->first();
        if (! $this->mayTake($by, $event)) {
            return StandardRefusals::recordRefused(Permission::EventsCheckInSignatureRequestCreate);
        }
        if ($stored === null) {
            return StandardRefusals::notFound();
        }
        if ($event->canceled_at !== null) {
            return EventRepository::canceled();
        }
        if ($event->attendance_submitted_at !== null) {
            return self::submittedRefusal();
        }
        $unconfirmed = CheckIns::unconfirmed($registration);
        if ($unconfirmed !== null) {
            return $unconfirmed;
        }
        $person = Person::query()->whereKey($registration->person_id)->firstOrFail();
        $meeting = EventMeeting::query()->whereKey($stored->event_meeting_id)->firstOrFail();
        $left = $stored->checked_in_at !== null || ! $this->onTheMeetingsDay($meeting) ? [] : $this->checks->notCurrentIn($this->checks->askedOf($event), $person);
        if ($left === []) {
            return self::notWaiting($person->display_name);
        }
        $chosen = $documentId === null ? $left[0] : null;
        foreach ($documentId === null ? [] : $left as $one) {
            $chosen ??= $one['document']->public_id === $documentId ? $one : null;
        }
        if ($chosen === null) {
            return self::nothingLeftThere($person->display_name);
        }

        return new WaitingCheckIn($event, $stored, $person, $chosen['document'], $chosen['version']);
    }

    /**
     * Make a code for a person to sign an agreement at onboarding, with no check-in, under the locks of
     * {@see personUnderLock()}.
     *
     * @param  Person  $person  The person the path names.
     * @param  Document  $agreement  The agreement to sign.
     * @param  ActedBy  $by  The admin who pressed, or the integration key that called.
     * @return MadeSignatureRequest|Refusal A refusal as {@see personUnderLock()} gives one.
     */
    public function makePersonCode(Person $person, Document $agreement, ActedBy $by): MadeSignatureRequest|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($person, $agreement, $by): MadeSignatureRequest|Refusal {
            $refused = $this->personUnderLock($person, $agreement, $by);
            if ($refused !== null) {
                return $refused;
            }
            $now = CarbonImmutable::instance($this->days->now());
            $secret = rtrim(strtr(base64_encode($this->random->bytes(self::SECRET_BYTES)), '+/', '-_'), '=');
            $request = new SignatureRequest([
                'event_check_in_id' => null,
                'person_id' => $person->id,
                'document_id' => $agreement->id,
                'delivery' => SignatureRequestDelivery::Code,
                ...$this->keyColumns->columns($by, 'signature_requests', 'made'),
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
     * Make a code for a person to sign an agreement at a check-in tablet, with no check-in, from a credential
     * shown there, inside the caller's transaction: the person's row held for update, and the key's after it,
     * so that two scans for one person are taken one after the other and a key revoked meanwhile makes none.
     * Nothing else is asked here: the caller found the person by the credential and the agreement as the
     * first the tablet's place requires that they are not current in.
     *
     * @param  Person  $person  The person the credential names.
     * @param  Document  $agreement  The agreement to sign.
     * @param  AccessCredentialType  $type  The type of credential shown, a badge or a class pass.
     * @param  ActedBy  $by  The tablet's key.
     * @return MadeSignatureRequest|Refusal A refusal: `permissionMissing` at the records naming
     *                                      `events.signatureRequest.create` for a key that no longer holds it, as
     *                                      the permission step answers one, which the operation marks;
     *                                      `notFound` for a person merged away meanwhile.
     */
    public function makeHardwareCode(Person $person, Document $agreement, AccessCredentialType $type, ActedBy $by): MadeSignatureRequest|Refusal
    {
        $stored = Person::query()->whereKey($person->id)->lockForUpdate()->first();
        $key = $by->key;
        $keyMay = $key !== null && IntegrationKey::query()->whereKey($key->id)->lockForUpdate()->exists() && $this->keysWhoMaySignAtHardware([$key->id]) !== [];
        if (! $keyMay) {
            return StandardRefusals::recordRefused(Permission::EventsSignatureRequestCreate);
        }
        if ($stored === null || $stored->isMerged()) {
            return StandardRefusals::notFound();
        }
        $now = CarbonImmutable::instance($this->days->now());
        $secret = rtrim(strtr(base64_encode($this->random->bytes(self::SECRET_BYTES)), '+/', '-_'), '=');
        $request = new SignatureRequest([
            'event_check_in_id' => null,
            'person_id' => $stored->id,
            'document_id' => $agreement->id,
            'delivery' => SignatureRequestDelivery::Code,
            ...$this->keyColumns->columns($by, 'signature_requests', 'made'),
            'secret_fingerprint' => self::fingerprint($secret),
            'sent_to_address' => null,
            'address_typed' => false,
            'credential_type' => $type,
            'expires_at' => $now->addSeconds(max(RegistrationSettings::LEAST_SIGNATURE_REQUEST_CODE_SECONDS, $this->settings->integer(RegistrationSettings::SIGNATURE_REQUEST_CODE_SECONDS))),
        ]);
        $request->save();
        $this->log->info('A signature request was made at a check-in tablet', ['signatureRequestId' => $request->public_id, 'personId' => $stored->public_id, 'agreementId' => $agreement->public_id]);

        return new MadeSignatureRequest($request, $secret);
    }

    /**
     * Why no request may be made for a person to sign an agreement now, if none may, asked holding the
     * person's row and the maker's for update, the lower key first, so that two presses for one person, or
     * by one maker, are taken one after the other; a key that makes it is its maker, its row held after the
     * person's. Called inside the transaction the request is made in.
     *
     * @param  Person  $person  The person the path names.
     * @param  Document  $agreement  The agreement to sign.
     * @param  ActedBy  $by  The admin who pressed, or the integration key that called.
     * @return ?Refusal `permissionMissing` at the records naming `members.signatureRequest.create` for a
     *                  maker suspended or no longer holding it by a role, or a key that no longer holds it, as
     *                  the permission step answers one, which the operation marks; `notFound` for a person
     *                  merged away;
     *                  `alreadySigned` for a person current in it; `ageNeeded` for a person with no age
     *                  on record, neither a date of birth nor an age saved, so it is not known whether a
     *                  parent or guardian signs with them. A person under 18 is asked for, and signs with
     *                  a parent or guardian on the same request.
     */
    public function personUnderLock(Person $person, Document $agreement, ActedBy $by): ?Refusal
    {
        $maker = $by->person;
        $held = Person::query()->whereKey(array_values(array_unique([$person->id, ...($maker === null ? [] : [$maker->id])])))->orderBy('id')->lockForUpdate()->get()->keyBy('id')->all();
        $stored = $held[$person->id] ?? null;
        $now = CarbonImmutable::instance($this->days->now());
        $makerMay = match (true) {
            $maker !== null => isset($held[$maker->id]) && ! $held[$maker->id]->isMerged() && $this->makersWhoMayRecord([$maker->id], $now) !== [],
            $by->key !== null => IntegrationKey::query()->whereKey($by->key->id)->lockForUpdate()->exists() && $this->keysWhoMayRecord([$by->key->id]) !== [],
            default => false,
        };
        if (! $makerMay) {
            return StandardRefusals::recordRefused(Permission::MembersSignatureRequestCreate);
        }
        if ($stored === null || $stored->isMerged()) {
            return StandardRefusals::notFound();
        }
        if ($this->agreements->isCurrent($stored, $agreement, $now)) {
            return new Refusal(RefusalCode::AlreadySigned, "{$stored->display_name} has signed this already.", 'The person is current in the agreement.');
        }
        if (! $this->minors->getAgeOnRecord($stored)->isKnown()) {
            return new Refusal(RefusalCode::AgeNeeded, "Say whether {$stored->display_name} is 18 or older, or under 18, first.", 'The person has no date of birth and no age saved, so whether a parent or guardian signs with them is not known; changePerson saves statedAge.');
        }

        return null;
    }

    /**
     * Whether a secret is a code's own: true, or the refusal `notFound`, exactly as for a request that does
     * not exist, once the wrong secret is written as a refused credential against the caller's address; the
     * rate limit step counts the refusal once, as a failure of the operation's class. A request with no code, an email's, has no secret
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
        $this->failures->recordRefusedCredential($callerAddress);

        return StandardRefusals::notFound();
    }

    /**
     * Whether a caller who sent no secret holds the emailed link of this very request (SEC-32): true where
     * the caller's token carries the scope `signatureRequestLink` and was issued for this request; the
     * refusal `notFound`, exactly as for a request that does not exist, written as no refused credential and
     * counted by the rate limit step as a failure of the class, for a token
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
        $subject = $this->subjects->getSubject($caller);

        return $subject instanceof SignatureRequest && $subject->id === $request->id ? true : StandardRefusals::notFound();
    }

    /**
     * Sign one part of the document a request asks through it, its secret proven, in one transaction: the
     * request locked, asked to be `open`, and the part recorded for its person at the check-in, naming the request.
     * A code a check-in tablet's key made signs at the tablet, with the type of credential its check-in
     * was made by and who had pointed the tablet at the class, each copied now and never again; nothing
     * the caller sends sets either, and neither refuses anything.
     * The name is taken as typed. For a person under 18 the caller says whose part it is: their own, or a
     * parent's or guardian's, which is recorded as by a guardian not on record. An adult signs their own.
     *
     * @param  SignatureRequest  $request  The request.
     * @param  string  $documentId  The id of the document that must be signed, the agreement signed.
     * @param  int  $versionNumber  The version read and signed.
     * @param  string  $nameAsSigned  The name as typed.
     * @param  ?AgreementSigner  $signer  Whose part it is; null where none was said.
     * @return SignatureRequest|Refusal A refusal: `signatureRequestRefused` for a request that is not
     *                                  open; `unknownReference` naming `documentId` or `versionNumber`
     *                                  for an agreement that is not the one the request asks, or a
     *                                  version not on file; `signerNeeded` naming `signer` for a person
     *                                  under 18 with no part said; `notUnder18` naming `signer` for a
     *                                  guardian's part of an adult; `alreadySigned` for a part signed
     *                                  through this request already, or one that counts already, as the
     *                                  agreements part refuses one; `versionNotCurrent`; `audienceExcludes`
     *                                  for a person the agreement is not for.
     */
    public function sign(SignatureRequest $request, string $documentId, int $versionNumber, string $nameAsSigned, ?AgreementSigner $signer = null): SignatureRequest|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($request, $documentId, $versionNumber, $nameAsSigned, $signer): SignatureRequest|Refusal {
            $locked = SignatureRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            if ($this->statusesOf([$locked])[$locked->id] !== SignatureRequestStatus::Open) {
                return self::refused();
            }
            if ($locked->isForPerson()) {
                return $this->signForPerson($locked, $documentId, $versionNumber, $nameAsSigned, $signer);
            }
            $tablet = $this->tabletOf($locked);
            $checkIn = EventCheckIn::query()->whereKey($locked->event_check_in_id)->firstOrFail();
            $event = $this->eventOf($locked) ?? throw new \LogicException('A check-in\'s request has a class.');
            $person = Person::query()->whereKey(Registration::query()->whereKey($checkIn->event_registration_id)->value('person_id'))->firstOrFail();
            $asked = $this->askedVersionsOf([$locked])[$locked->id] ?? null;
            if ($asked === null) {
                return self::refused();
            }
            $agreement = $this->repository->find($documentId);
            if ($agreement === null || $agreement->id !== $asked->document_id) {
                return new Refusal(RefusalCode::UnknownReference, 'That is not the agreement this asks you to sign.', 'documentId is not the id of the document the request asks.', ['documentId' => 'Not the agreement this request asks.']);
            }
            $version = $this->repository->findVersion($agreement, $versionNumber);
            if ($version === null) {
                return new Refusal(RefusalCode::UnknownReference, 'That agreement has no version with that number.', 'versionNumber names no version of the agreement.', ['versionNumber' => 'The agreement has no such version.']);
            }
            $signed = $tablet === null
                ? $this->recordPart($locked, $version, $person, $nameAsSigned, AgreementSigningPlace::CheckIn, $signer)
                : $this->recordPart(
                    $locked, $version, $person, $nameAsSigned, AgreementSigningPlace::CheckInTablet, $signer,
                    $checkIn->credential_type,
                    $tablet->pointed_event_id === $event->id ? $tablet->pointed_by_person_id : null,
                );
            if ($signed instanceof Refusal) {
                return $signed;
            }
            $this->log->info('An agreement was signed through a signature request at a check-in', ['signatureRequestId' => $locked->public_id, 'signatureId' => $signed->public_id]);

            return $locked;
        });
    }

    /**
     * Record one part of a signature through a locked, open request, inside the transaction of
     * {@see sign()}: for a person under 18, as {@see Minors} decides it, the part said, the guardian's in
     * the name typed with no guardian on record named; for anyone else their own. A part signed through
     * this request already is refused, so one request takes each part once, whether or not the agreement's
     * signatures run out; a later request takes a renewal. A part that counts already is refused as the
     * agreements part's one rule refuses it.
     *
     * @param  SignatureRequest  $locked  The request, locked.
     * @param  DocumentVersion  $version  The version signed.
     * @param  Person  $person  The person the request is for.
     * @param  string  $nameAsSigned  The name as typed.
     * @param  AgreementSigningPlace  $place  Where it is signed: at a check-in, at a check-in tablet, or at onboarding.
     * @param  ?AgreementSigner  $signer  Whose part it is; null where none was said.
     * @param  ?AccessCredentialType  $credentialType  At a check-in tablet, the type of credential the
     *                                                 check-in was made by; null where none was shown,
     *                                                 and at every other place.
     * @param  ?int  $pointedByPersonKey  At a check-in tablet, who had pointed it at the class; null where
     *                                    nobody on record had, and at every other place.
     * @return AgreementSignature|Refusal A refusal as {@see sign()} gives one.
     */
    private function recordPart(SignatureRequest $locked, DocumentVersion $version, Person $person, string $nameAsSigned, AgreementSigningPlace $place, ?AgreementSigner $signer, ?AccessCredentialType $credentialType = null, ?int $pointedByPersonKey = null): AgreementSignature|Refusal
    {
        $minor = $this->minors->isUnder18($person);
        if ($minor && $signer === null) {
            return new Refusal(RefusalCode::SignerNeeded, "Say who is signing: {$person->display_name} or a parent or guardian.", 'The person is under 18, so both they and a parent or guardian sign; signer says whose part this is.', ['signer' => 'Say who is signing.']);
        }
        if (! $minor && $signer === AgreementSigner::Guardian) {
            return new Refusal(RefusalCode::NotUnder18, "{$person->display_name} signs this themselves.", 'The person is not under 18, so only their own part is signed.', ['signer' => 'An adult signs only their own part.']);
        }
        $part = new RecordSignatureRequest($version, $person, $nameAsSigned, $place, signatureRequestKey: $locked->id, guardianNotOnRecord: $signer === AgreementSigner::Guardian, credentialType: $credentialType, pointedByPersonKey: $pointedByPersonKey);
        $own = $signer === AgreementSigner::Guardian ? AgreementSigner::Guardian : AgreementSigner::Person;
        foreach (AgreementSignature::query()->where('signature_request_id', $locked->id)->whereDoesntHave('void')->get() as $given) {
            if ($given->signer() === $own) {
                $name = $own === AgreementSigner::Person ? $person->display_name : 'A parent or guardian';

                return new Refusal(RefusalCode::AlreadySigned, "{$name} has signed this already.", "The {$own->value}'s part was signed through this signature request already.");
            }
        }
        $already = $this->signatures->alreadySigned($part);
        if ($already !== null) {
            return $already;
        }

        return $this->agreements->recordSignature($part);
    }

    /**
     * The check-in tablet a check-in's request is signed at, where its key is a tablet's own and it is a
     * code shown there, read under a shared lock until the signing's transaction ends, so that pointing or
     * releasing it waits and what is copied from it is what it holds at the moment of signing (AGR-2,
     * HW-11); null for a request a person, or any other key, made, and for a link a tablet's key had
     * emailed, which the person signs on their own phone wherever they are. A key names its hardware for
     * good.
     *
     * @param  SignatureRequest  $locked  The check-in's request, locked.
     */
    private function tabletOf(SignatureRequest $locked): ?Hardware
    {
        if ($locked->made_by_integration_key_id === null || $locked->delivery !== SignatureRequestDelivery::Code) {
            return null;
        }
        $hardwareKey = IntegrationKey::query()->whereKey($locked->made_by_integration_key_id)->value('hardware_id');
        if ($hardwareKey === null) {
            return null;
        }
        $piece = Hardware::query()->whereKey($hardwareKey)->sharedLock()->first();

        return $piece !== null && $piece->typeOf() === HardwareType::CheckInTablet ? $piece : null;
    }

    /**
     * Sign a request made for a person, locked and open, inside the transaction of {@see sign()}: in its own
     * agreement, at its current version, naming the request, one part as {@see recordPart()} records it. One
     * made at a check-in tablet is signed at the place `checkInTablet`, with the type of credential shown and
     * nobody who pointed the tablet; any other at the place `onboarding`.
     *
     * @param  SignatureRequest  $locked  The request, locked.
     * @param  string  $documentId  The id of the document that must be signed, the agreement signed.
     * @param  int  $versionNumber  The version read and signed.
     * @param  string  $nameAsSigned  The name as typed.
     * @param  ?AgreementSigner  $signer  Whose part it is; null where none was said.
     * @return SignatureRequest|Refusal A refusal as {@see sign()} gives one.
     */
    private function signForPerson(SignatureRequest $locked, string $documentId, int $versionNumber, string $nameAsSigned, ?AgreementSigner $signer): SignatureRequest|Refusal
    {
        ['person' => $person, 'agreement' => $own] = $this->subjectOf($locked) ?? throw new \LogicException('A request made for a person names one.');
        $agreement = $this->repository->find($documentId);
        if ($agreement === null || $agreement->id !== $own->id) {
            return new Refusal(RefusalCode::UnknownReference, 'That is not the agreement this asks you to sign.', 'documentId is not the id of the agreement the request asks.', ['documentId' => 'Not the agreement this request asks.']);
        }
        $version = $this->repository->findVersion($agreement, $versionNumber);
        if ($version === null) {
            return new Refusal(RefusalCode::UnknownReference, 'That agreement has no version with that number.', 'versionNumber names no version of the agreement.', ['versionNumber' => 'The agreement has no such version.']);
        }
        $atHardware = $locked->credential_type;
        $signed = $atHardware === null
            ? $this->recordPart($locked, $version, $person, $nameAsSigned, AgreementSigningPlace::Onboarding, $signer)
            : $this->recordPart($locked, $version, $person, $nameAsSigned, AgreementSigningPlace::CheckInTablet, $signer, $atHardware);
        if ($signed instanceof Refusal) {
            return $signed;
        }
        $this->log->info($atHardware === null ? 'An agreement was signed through a signature request made for a person' : 'An agreement was signed through a signature request made at a check-in tablet', ['signatureRequestId' => $locked->public_id, 'signatureId' => $signed->public_id]);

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
     * @return Page<SignatureRequest>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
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
     * @return Page<SignatureRequest>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function pageOfPerson(Person $person, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = SignatureRequest::query()->where('person_id', $person->id)->whereNull('event_check_in_id')->orderByDesc('id');

        /** @var Page<SignatureRequest>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * The newest signature given through each of some requests, by the requests' row keys, in one
     * statement: for a person under 18, whose two parts may both be signed through one request, the part
     * signed last.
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
            $signatures[(int) $signature->signature_request_id] = $signature;
        }

        return $signatures;
    }

    /**
     * Where each of some requests stands now, by the first that fits, in a fixed number of statements for
     * each event and each maker of a check-in's request, and for each person of a request made for a
     * person. Either is `signed` once a signature names it that made its person current when it was given,
     * as the agreements part judges it ({@see AgreementSignatures::currentWhenSigned()}): an adult's first,
     * and for a person under 18 the second of their two parts. Until then a request that names a signature
     * is judged as one that names none. A check-in's request:
     *
     * - `signed`: a signature names it that made its person current;
     * - `open`: it has not run out; today, in the organization's days, is the day of its check-in's
     *   meeting, so it ends with that day whatever its link has left; its registration is confirmed; its
     *   check-in still waits on the document it asks, not checked in, the event still asking it, and its
     *   person not current in it; the
     *   event is neither canceled nor submitted; its maker is not suspended
     *   and still teaches the class or checks people in to every class by a role, or, made by a key, the
     *   key still holds the class's check-in; and, for a code, it is the newest code of its check-in;
     * - `ended`: otherwise.
     *
     * A request made for a person, at onboarding or at a check-in tablet:
     *
     * - `signed`: a signature names it that made its person current;
     * - `open`: it has not run out; its person is not merged away, and not current in its agreement; its
     *   maker is not suspended and holds `members.signatureRequest.create` by a role now, or, made by a key, the
     *   key holds it now; one made at a check-in tablet is open instead while the tablet's key holds
     *   `events.signatureRequest.create` now, never by `members.signatureRequest.create`; and, for a code, it is
     *   the newest code for that person and agreement among the requests made for a person, those of both
     *   places together, so a scan at a tablet ends an admin's code from onboarding for the same agreement,
     *   and the reverse;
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
        $newestSigned = $this->signaturesOf($requests);
        $people = Person::query()->whereKey(array_values(array_unique(array_map(static fn (SignatureRequest $request): int => $request->person_id, $requests))))->get()->keyBy('id')->all();
        $agreements = Document::query()->whereKey(array_values(array_unique(array_map(static fn (SignatureRequest $request): int => $request->document_id, $requests))))->get()->keyBy('id')->all();
        // Asked once for each person, of every agreement their requests ask, now and when each was signed through: a person's page is one person.
        $current = [];
        $whenSigned = [];
        foreach ($people as $person) {
            $theirs = [];
            $given = [];
            foreach ($requests as $request) {
                if ($request->person_id === $person->id && isset($agreements[$request->document_id])) {
                    $theirs[$request->document_id] = $agreements[$request->document_id];
                    if (isset($newestSigned[$request->id])) {
                        $given[] = $newestSigned[$request->id];
                    }
                }
            }
            $standing = $this->signatures->currentNowAndWhenSigned($person, array_values($theirs), $now, $given);
            foreach ($standing['current'] as $agreementRowKey => $isCurrent) {
                $current[$agreementRowKey][$person->id] = $isCurrent;
            }
            $whenSigned += $standing['whenSigned'];
        }
        $signed = [];
        foreach ($newestSigned as $requestKey => $signature) {
            if ($whenSigned[$signature->id] ?? false) {
                $signed[$requestKey] = true;
            }
        }
        $newest = [];
        foreach (SignatureRequest::query()->whereNull('event_check_in_id')->whereIn('person_id', array_keys($people))->where('delivery', SignatureRequestDelivery::Code->value)->selectRaw('person_id, document_id, max(id) as newest')->groupBy('person_id', 'document_id')->toBase()->get() as $row) {
            $newest[(int) $row->person_id.':'.(int) $row->document_id] = (int) $row->newest;
        }
        $mayRecord = $this->makersWhoMayRecord(array_values(array_unique(array_filter(array_map(static fn (SignatureRequest $request): ?int => $request->made_by_person_id, $requests)))), $now);
        $keysMayRecord = $this->keysWhoMayRecord(array_values(array_unique(array_filter(array_map(static fn (SignatureRequest $request): ?int => $request->isMadeAtHardware() ? null : $request->made_by_integration_key_id, $requests)))));
        $keysMaySign = $this->keysWhoMaySignAtHardware(array_values(array_unique(array_filter(array_map(static fn (SignatureRequest $request): ?int => $request->isMadeAtHardware() ? $request->made_by_integration_key_id : null, $requests)))));

        $statuses = [];
        foreach ($requests as $request) {
            $person = $people[$request->person_id] ?? null;
            $statuses[$request->id] = match (true) {
                isset($signed[$request->id]) => SignatureRequestStatus::Signed,
                $person !== null
                    && $request->expires_at > $now
                    && ! $person->isMerged()
                    && ($current[$request->document_id][$person->id] ?? false) === false
                    && match (true) {
                        $request->made_by_person_id !== null => isset($mayRecord[$request->made_by_person_id]),
                        $request->isMadeAtHardware() => isset($keysMaySign[$request->made_by_integration_key_id ?? 0]),
                        default => isset($keysMayRecord[$request->made_by_integration_key_id ?? 0]),
                    }
                && ($request->delivery !== SignatureRequestDelivery::Code || ($newest[$request->person_id.':'.$request->document_id] ?? null) === $request->id) => SignatureRequestStatus::Open,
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
        $signed = $this->completed($requests);
        $checkInKeys = array_values(array_unique(array_map(static fn (SignatureRequest $request): int => (int) $request->event_check_in_id, $requests)));
        $checkIns = EventCheckIn::query()->whereKey($checkInKeys)->get()->keyBy('id')->all();
        $meetings = EventMeeting::query()->whereKey(array_values(array_unique(array_map(static fn (EventCheckIn $checkIn): int => $checkIn->event_meeting_id, $checkIns))))->get()->keyBy('id')->all();
        $registrations = Registration::query()->whereKey(array_values(array_unique(array_map(static fn (EventCheckIn $checkIn): int => $checkIn->event_registration_id, $checkIns))))->get()->keyBy('id')->all();
        $events = Event::query()->whereKey(array_values(array_unique(array_map(static fn (Registration $registration): int => $registration->event_id, $registrations))))->get()->keyBy('id')->all();
        $waiting = $this->waitingOf($requests, $checkIns, $registrations, $events);
        $newest = [];
        foreach (SignatureRequest::query()->whereIn('event_check_in_id', $checkInKeys)->where('delivery', SignatureRequestDelivery::Code->value)->selectRaw('event_check_in_id, max(id) as newest')->groupBy('event_check_in_id')->toBase()->get() as $row) {
            $newest[(int) $row->event_check_in_id] = (int) $row->newest;
        }
        $makerKeys = array_values(array_unique(array_filter(array_map(static fn (SignatureRequest $request): ?int => $request->made_by_person_id, $requests))));
        $mayTake = $this->makersWhoMayTake($makerKeys, array_keys($events), $now);
        $keyPairs = [];
        foreach ($requests as $request) {
            $checkIn = $checkIns[(int) $request->event_check_in_id] ?? null;
            $registration = $checkIn === null ? null : ($registrations[$checkIn->event_registration_id] ?? null);
            if ($request->made_by_integration_key_id !== null && $registration !== null) {
                $keyPairs[$registration->event_id.':'.$request->made_by_integration_key_id] = [$request->made_by_integration_key_id, $registration->event_id];
            }
        }
        $keysMayTake = $this->keysWhoMayTake(array_values($keyPairs), $events);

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
                    && isset($waiting[$request->id])
                    && $event->canceled_at === null
                    && $event->attendance_submitted_at === null
                    && ($request->made_by_person_id !== null ? isset($mayTake[$event->id.':'.$request->made_by_person_id]) : isset($keysMayTake[$event->id.':'.($request->made_by_integration_key_id ?? 0)]))
                    && ($request->delivery !== SignatureRequestDelivery::Code || ($newest[$checkInKey] ?? null) === $request->id) => SignatureRequestStatus::Open,
                default => SignatureRequestStatus::Ended,
            };
        }

        return $statuses;
    }

    /**
     * Which of some check-ins' requests are signed: a signature names it that made its person current when
     * it was given, as {@see statusesOf()} says.
     *
     * @param  list<SignatureRequest>  $requests  The requests.
     * @return array<int, true> By the requests' row keys.
     */
    private function completed(array $requests): array
    {
        $newest = $this->signaturesOf($requests);
        $current = $this->signatures->currentWhenSigned(array_values($newest));
        $completed = [];
        foreach ($newest as $requestKey => $signature) {
            if ($current[$signature->id] ?? false) {
                $completed[$requestKey] = true;
            }
        }

        return $completed;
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
     * Whether a maker may make a request for a class now: a person who teaches it, or whom a role gives
     * every class's check-in, as {@see makersWhoMayTake()} asks it; a key that holds the class's check-in,
     * as {@see keysWhoMayTake()} asks it.
     *
     * @param  ActedBy  $by  The person, or the integration key; the system makes none.
     * @param  Event  $event  The class.
     */
    private function mayTake(ActedBy $by, Event $event): bool
    {
        if ($by->key !== null) {
            return $this->keysWhoMayTake([[$by->key->id, $event->id]], [$event->id => $event]) !== [];
        }

        return $by->person !== null && isset($this->makersWhoMayTake([$by->person->id], [$event->id], CarbonImmutable::instance($this->days->now()))[$event->id.':'.$by->person->id]);
    }

    /**
     * The makers who still may let a person sign at each of some classes: not suspended, and teaching the
     * class or holding `events.checkInSignatureRequest.create` for every class by a role.
     *
     * @param  list<int>  $makerKeys  The makers' row keys.
     * @param  list<int>  $eventKeys  The events' row keys.
     * @param  CarbonImmutable  $now  The moment asked about.
     * @return array<string, true> By `eventKey:makerKey`.
     */
    private function makersWhoMayTake(array $makerKeys, array $eventKeys, CarbonImmutable $now): array
    {
        $suspended = array_fill_keys($this->suspensions->listSuspendedAt($makerKeys, $now), true);
        $may = [];
        foreach ($makerKeys as $makerKey) {
            if (isset($suspended[$makerKey])) {
                continue;
            }
            $everywhere = $this->grants->of($makerKey)->isGranted(Permission::EventsCheckInSignatureRequestCreate);
            foreach ($everywhere ? $eventKeys : $this->teaching->listTaught($makerKey, $eventKeys) as $eventKey) {
                $may[$eventKey.':'.$makerKey] = true;
            }
        }

        return $may;
    }

    /**
     * The makers who still may let a person sign at onboarding: not suspended, and holding
     * `members.signatureRequest.create` for everyone by a role, read once for all of them, whatever their
     * number.
     *
     * @param  list<int>  $makerKeys  The makers' row keys.
     * @param  CarbonImmutable  $now  The moment asked about.
     * @return array<int, true> By the makers' row keys.
     */
    private function makersWhoMayRecord(array $makerKeys, CarbonImmutable $now): array
    {
        $suspended = array_fill_keys($this->suspensions->listSuspendedAt($makerKeys, $now), true);
        $everywhere = [];
        foreach ($this->grants->listHolders(Permission::MembersSignatureRequestCreate) as $holding) {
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
     * The integration keys that still may let a person sign: each live, and holding
     * `members.signatureRequest.create` as it was given it, read for them all at once, whatever their number.
     *
     * @param  list<int>  $keyKeys  The keys' row keys.
     * @return array<int, true> By the keys' row keys.
     */
    private function keysWhoMayRecord(array $keyKeys): array
    {
        return $this->keysWhoMay($keyKeys, Permission::MembersSignatureRequestCreate);
    }

    /**
     * The integration keys that still may let a person sign through a request made at a check-in tablet:
     * each live, and holding `events.signatureRequest.create` as it was given it, read for them all at once,
     * whatever their number.
     *
     * @param  list<int>  $keyKeys  The keys' row keys.
     * @return array<int, true> By the keys' row keys.
     */
    private function keysWhoMaySignAtHardware(array $keyKeys): array
    {
        return $this->keysWhoMay($keyKeys, Permission::EventsSignatureRequestCreate);
    }

    /**
     * The integration keys that, calling alone, may use an operation that requires a permission, as the
     * permission function answers it, in two statements and the reads of what they hold, however many.
     *
     * @param  list<int>  $keyKeys  The keys' row keys.
     * @param  Permission  $permission  The permission.
     * @return array<int, true> By the keys' row keys.
     */
    private function keysWhoMay(array $keyKeys, Permission $permission): array
    {
        if ($keyKeys === []) {
            return [];
        }
        $keys = IntegrationKey::query()->whereKey($keyKeys)->get(['id', 'public_id'])->all();
        $may = array_flip($this->keysMay->listAuthorizedKeys(array_values(array_map(static fn (IntegrationKey $key): PublicId => $key->publicId(), $keys)), $permission));
        $answers = [];
        foreach ($keys as $key) {
            if (isset($may[$key->public_id])) {
                $answers[$key->id] = true;
            }
        }

        return $answers;
    }

    /**
     * The integration keys that still may let a person sign at a check-in of a class: each live, and
     * holding `events.checkInSignatureRequest.create` at that class as its permissions and its maker give it now, which a
     * general key holds at every class and a check-in tablet's key only at the class its hardware reaches
     * now (HW-11), asked once for each key and class.
     *
     * @param  list<array{0: int, 1: int}>  $pairs  Each key's row key and the class's.
     * @param  array<int, Event>  $events  The classes, by their row keys.
     * @return array<string, true> By `eventKey:keyKey`.
     */
    private function keysWhoMayTake(array $pairs, array $events): array
    {
        $keys = $pairs === [] ? [] : IntegrationKey::query()->whereKey(array_values(array_unique(array_map(static fn (array $pair): int => $pair[0], $pairs))))->get()->keyBy('id')->all();
        $may = [];
        foreach ($pairs as [$keyKey, $eventKey]) {
            $key = $keys[$keyKey] ?? null;
            $event = $events[$eventKey] ?? null;
            if ($key !== null && $event !== null && $this->permissions->checkRecord(new Caller(CredentialType::IntegrationKey, integrationKeyId: $key->publicId()), Permission::EventsCheckInSignatureRequestCreate, $event) === true) {
                $may[$eventKey.':'.$keyKey] = true;
            }
        }

        return $may;
    }

    /**
     * The current version of the document each of some check-ins' requests asks, read in two statements; a
     * request whose document is no longer one that must be signed, or is retired, is left out, so it asks
     * nothing and reads ended.
     *
     * @param  list<SignatureRequest>  $requests  The requests, each a check-in's.
     * @return array<int, DocumentVersion> By the requests' row keys.
     */
    public function askedVersionsOf(array $requests): array
    {
        $documentOf = [];
        foreach ($requests as $request) {
            $documentOf[$request->id] = $request->document_id;
        }
        $documents = $documentOf === [] ? [] : array_values(Document::query()->whereKey(array_values(array_unique($documentOf)))->where('signing', true)->whereNull('retired_at')->get()->all());
        $current = $this->repository->currentVersions($documents);
        $asked = [];
        foreach ($documentOf as $requestKey => $documentKey) {
            if (isset($current[$documentKey])) {
                $asked[$requestKey] = $current[$documentKey];
            }
        }

        return $asked;
    }

    /**
     * Which of some check-ins' requests still have their check-in waiting on the document they ask: not checked
     * in, the document still among what the class asks to be signed ({@see RegistrationChecks::askedOf()}), and
     * its person not current in it, every person's parts read in one reading for them all.
     *
     * @param  list<SignatureRequest>  $requests  The requests, each a check-in's.
     * @param  array<int, EventCheckIn>  $checkIns  Their check-ins, by their row keys.
     * @param  array<int, Registration>  $registrations  Their registrations, by their row keys.
     * @param  array<int, Event>  $events  Their events, by their row keys.
     * @return array<int, true> By the requests' row keys.
     */
    private function waitingOf(array $requests, array $checkIns, array $registrations, array $events): array
    {
        $people = Person::query()->whereKey(array_values(array_unique(array_map(static fn (Registration $registration): int => $registration->person_id, $registrations))))->get()->keyBy('id')->all();
        $eventOf = [];
        $open = [];
        foreach ($requests as $request) {
            $checkIn = $checkIns[(int) $request->event_check_in_id] ?? null;
            $registration = $checkIn === null ? null : ($registrations[$checkIn->event_registration_id] ?? null);
            $event = $registration === null ? null : ($events[$registration->event_id] ?? null);
            if ($checkIn !== null && $checkIn->checked_in_at === null && $registration !== null && $event !== null && isset($people[$registration->person_id])) {
                $eventOf[$request->id] = $event;
                $open[] = $request;
            }
        }
        $versions = $this->askedVersionsOf($open);
        $askedOf = [];
        $pairs = [];
        foreach ($open as $request) {
            $version = $versions[$request->id] ?? null;
            if ($version === null) {
                continue;
            }
            $event = $eventOf[$request->id];
            $askedOf[$event->id] ??= $this->checks->askedOf($event);
            foreach ($askedOf[$event->id] as $one) {
                if ($one['document']->id === $version->document_id) {
                    $pairs[$request->id] = [$people[$registrations[$checkIns[(int) $request->event_check_in_id]->event_registration_id]->person_id], $one['document']];
                }
            }
        }
        $waiting = [];
        foreach ($this->signatures->partsOfEach($pairs, CarbonImmutable::instance($this->days->now())) as $requestKey => $parts) {
            if ($parts['stillToSign'] !== []) {
                $waiting[$requestKey] = true;
            }
        }

        return $waiting;
    }

    /**
     * The refusal of a signature request once the class's attendance is submitted: the one sentence, which the
     * practice class answers too (docs/design.md EVT-48).
     */
    public static function submittedRefusal(): Refusal
    {
        return new Refusal(RefusalCode::AttendanceSubmitted, 'Attendance for this class is submitted, so nobody more signs at its check-in.', 'The event\'s attendance is submitted.');
    }

    /**
     * The refusal of a signature request for a person who waits to sign nothing: the one sentence, which the
     * practice class answers too (docs/design.md EVT-48).
     *
     * @param  string  $name  The person's name, as the roster gives it.
     */
    public static function notWaiting(string $name): Refusal
    {
        return new Refusal(RefusalCode::NotWaiting, "{$name} isn't waiting to sign anything.", 'The check-in waits on nothing: it is checked in, or its person is current in everything the event asks.');
    }

    /**
     * The refusal of a signature request that names a document the person does not wait on: the one sentence,
     * which the practice class answers too (docs/design.md EVT-48).
     *
     * @param  string  $name  The person's name, as the roster gives it.
     */
    public static function nothingLeftThere(string $name): Refusal
    {
        return new Refusal(RefusalCode::UnknownReference, "{$name} has nothing left to sign there.", 'documentId names no document the check-in waits on: read the check-in\'s toSign.', ['documentId' => 'Not a document still to sign.']);
    }
}
