<?php

declare(strict_types=1);

namespace App\Services\Sessions\Practice;

use App\Contracts\SettingsReader;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Agreements\AgreementSigner;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Documents\DocumentBodyFormat;
use App\Enums\Programs\RosterScope;
use App\Enums\Registrations\RegistrationMessageArrivedBy;
use App\Enums\Registrations\RegistrationMessageWrittenAs;
use App\Enums\Registrations\SignatureRequestDelivery;
use App\Enums\Registrations\SignatureRequestStatus;
use App\Enums\Registrations\WalkInCodeStatus;
use App\Enums\Reimbursements\ReimbursementMethod;
use App\Enums\Reimbursements\ReimbursementRequestState;
use App\Enums\SessionChangeRequests\SessionChangeRequestState;
use App\Enums\SessionChangeRequests\SessionChangeRequestType;
use App\Enums\Sessions\AgeLine;
use App\Enums\Sessions\Attendance;
use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\ProgramType;
use App\Enums\Sessions\RegistrationState;
use App\Enums\Sessions\SessionPlaceType;
use App\Enums\Sessions\SessionPriceFor;
use App\Enums\Sessions\SessionRegistration;
use App\Enums\Sessions\SessionSeatsStatus;
use App\Enums\Sessions\WaitlistMode;
use App\Http\Resources\Calendar\CalendarArea;
use App\Http\Resources\Calendar\Session as SessionResource;
use App\Http\Resources\Calendar\SessionInstructor;
use App\Http\Resources\Calendar\SessionMissing;
use App\Http\Resources\Calendar\SessionNamed;
use App\Http\Resources\Calendar\SessionPlace;
use App\Http\Resources\Calendar\SessionSeats;
use App\Http\Resources\Calendar\SessionToSign;
use App\Http\Resources\Calendar\SessionYours;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Programs\Program;
use App\Http\Resources\Programs\ProgramDemand;
use App\Http\Resources\Programs\ProgramYours;
use App\Http\Resources\Programs\ProgramYoursInstructor;
use App\Http\Resources\Programs\WhoCanCome;
use App\Http\Resources\Programs\WhoCanComeLine;
use App\Http\Resources\Reference;
use App\Http\Resources\Registrations\CheckIn;
use App\Http\Resources\Registrations\CheckInToSign;
use App\Http\Resources\Registrations\Registrant;
use App\Http\Resources\Registrations\RegistrationMessage;
use App\Http\Resources\Registrations\SignatureRequest;
use App\Http\Resources\Registrations\SignatureRequestAgreement;
use App\Http\Resources\Registrations\SignatureRequestSession;
use App\Http\Resources\Registrations\WalkInCode;
use App\Http\Resources\Registrations\WalkInCodeRegistration;
use App\Http\Resources\Reimbursements\ReimbursementReceipt;
use App\Http\Resources\Reimbursements\ReimbursementRequest;
use App\Http\Resources\SessionChangeRequests\PendingChangeRequest;
use App\Http\Resources\SessionChangeRequests\SessionChangeRequest;
use App\Http\Resources\SessionChangeRequests\SessionChangeRequestMove;
use App\Http\Resources\SessionRequests\SessionSummary;
use App\Http\Resources\Sessions\EffectiveTerms;
use App\Http\Resources\Sessions\PricingLevel;
use App\Http\Resources\Sessions\SessionLink;
use App\Http\Resources\TimeEntries\TimeEntry;
use App\Models\People\Person;
use App\Models\Programs\Program as ProgramRecord;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Registrations\RegistrationChecks;
use App\Services\Registrations\RegistrationMessages;
use App\Services\Sessions\EarlyStarts;
use App\Services\Sessions\SessionDays;
use App\Services\Sessions\SessionResources;
use App\Support\Documents\MarkdownText;
use App\Support\Files\PictureUrls;
use App\Support\People\MaskedEmail;
use App\Support\Sessions\PracticeIds;
use App\Support\System\SystemSettings;

/**
 * The practice session's records as the API answers them (docs/design.md EVT-48), built from what was pressed
 * ({@see PracticeState}) in the resource classes the real operations answer with, so a client draws them with
 * the code it draws any class with. Every field is the one an instructor of a real class is given; the answer
 * writer then gives the caller what the practice session's instructor may see ({@see PracticeWriter}). Each person
 * and record is made in memory only, with a row key no row of the database has, and is never saved.
 */
final readonly class PracticeResources
{
    /** How long before the class was first read today it started, in seconds. */
    public const int STARTED_BEFORE = 600;

    /** How long the class lasts, in seconds. */
    public const int LENGTH = 7200;

    /** How many seats the class has. */
    private const int SEATS = 12;

    /** How long a code shown lasts, in seconds, as a walk-in code and a code to sign do. */
    public const int CODE_SECONDS = 600;

    /** The size of the roster photo, a square, in pixels. */
    public const int PHOTO_PIXELS = 240;

    /**
     * @param  PictureUrls  $addresses  The address of a roster photo and a receipt.
     * @param  SettingsReader  $settings  The organization's currency.
     * @param  SessionDays  $days  The organization's days.
     * @param  EarlyStarts  $early  When check-in at the class opens.
     */
    public function __construct(
        private PictureUrls $addresses,
        private SettingsReader $settings,
        private SessionDays $days,
        private EarlyStarts $early,
    ) {}

    /**
     * The class, as readSession answers it to its instructor.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     * @param  Person  $instructor  Who is calling, who teaches it.
     * @param  \DateTimeImmutable  $now  Now.
     */
    public function event(array $state, Person $instructor, \DateTimeImmutable $now): SessionResource
    {
        $starts = self::startsAt($state);
        $submitted = self::moment($state['submitted'] ?? null);
        $people = self::onRoster($state);
        $agreements = [new SessionToSign(PracticeIds::id(PracticeIds::DOCUMENT), 1, PracticeRoster::DOCUMENT)];
        $ask = SessionResources::agreementsAsk($agreements);
        $closed = RegistrationChecks::closed();
        $change = self::pendingChange($state);
        $here = array_values(array_filter($people, static fn (string $key): bool => self::in($state, $key) !== null));

        return new SessionResource(
            id: PracticeIds::id(PracticeIds::EVENT),
            title: PracticeRoster::TITLE,
            whoCanCome: self::whoCanCome(),
            startsAt: $starts,
            endsAt: $starts->modify('+'.self::LENGTH.' seconds'),
            startsOn: $this->dayOf($starts),
            whole: true,
            description: $this->description($state),
            descriptionText: MarkdownText::plain($this->description($state)),
            type: ProgramType::ClassProgram,
            program: new SessionNamed(PracticeIds::PROGRAM, PracticeRoster::TITLE),
            categories: [],
            place: new SessionPlace(SessionPlaceType::Area, self::area(), null, null),
            areas: [new CalendarArea(self::area(), null, null)],
            registration: SessionRegistration::Here,
            seats: new SessionSeats(self::SEATS, self::SEATS - count($people), SessionSeatsStatus::Many),
            pricingLevels: [$this->pricingLevel(false)],
            priceFor: SessionPriceFor::Member,
            lowestPrice: $this->free(),
            severalPricingLevels: false,
            asks: $ask === null ? [] : [$ask],
            agreementsAsked: true,
            agreements: $agreements,
            dateOfBirthAsked: false,
            over: $now >= $starts->modify('+'.self::LENGTH.' seconds'),
            started: $now >= $starts,
            pricingLevelChangeAllowed: false,
            registrationClosesHoursBefore: 0,
            cancelHoursBefore: 24,
            cancellationFeePercent: 0,
            effectiveTerms: self::effectiveTerms($starts),
            effectiveReviewsAsked: false,
            yours: new SessionYours(
                registration: null,
                mayRegister: false,
                missing: new SessionMissing($closed->code, $closed->message),
                toSign: [],
                paymentUnderWay: false,
                waitlistEntry: null,
                mayTakeAttendance: $submitted === null,
                maySubmitAttendance: $submitted === null,
                mayMoveOrCancel: false,
                mayMessage: true,
                maySetLinks: true,
                others: [],
                reimbursementRequests: $this->reimbursements($state, $instructor),
            ),
            guestLimit: PracticeRoster::guests(PracticeRoster::GUESTS),
            requiredCertifications: [],
            grantedCertifications: [self::certification()],
            waitlistMode: WaitlistMode::Everyone,
            instructors: [new SessionInstructor($instructor->publicId(), $instructor->display_name, null)],
            registeredCount: count($people),
            registeredGuestCount: array_sum(array_map(static fn (string $key): int => PracticeRoster::guests($key), $people)),
            checkedInCount: count($here),
            completedCount: count(array_filter($people, static fn (string $key): bool => self::moment(self::marks($state, $key)['completed'] ?? null) !== null)),
            noShowCount: count(array_filter($people, static fn (string $key): bool => ($state['people'][$key]['noShow'] ?? false) === true)),
            guestsCheckedInCount: array_sum(array_map(static fn (string $key): int => self::guestsPresent($state, $key), $here)),
            rosterType: 'standard',
            attendanceSubmittedAt: $submitted,
            pendingChangeRequest: $change === null ? null : new PendingChangeRequest(PracticeIds::id($change['id']), $change['type']),
            documents: [],
            links: array_values(array_map(static fn (array $link): SessionLink => new SessionLink((string) $link['title'], (string) ($link['description'] ?? ''), (string) $link['url']), is_array($state['links'] ?? null) ? $state['links'] : [])),
            programLinks: [],
            inRun: false,
            itemIds: [],
            keepsMaterialsFee: false,
            checkInOpensAt: $this->early->opensAt($starts),
        );
    }

    /**
     * The roster, as listSessionRegistrations answers it, the first registered first.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     * @return list<Registrant>
     */
    public function registrants(array $state): array
    {
        return array_map(fn (string $key): Registrant => $this->registrant($state, $key), self::onRoster($state));
    }

    /**
     * One person's registration, as the roster answers it.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     * @param  string  $key  The person.
     */
    public function registrant(array $state, string $key): Registrant
    {
        $marks = self::marks($state, $key);
        $in = self::in($state, $key);
        $completed = self::moment($marks['completed'] ?? null);
        $messages = $this->messages($state, $key);
        $last = $messages === [] ? null : $messages[0]->createdAt;
        // Unread to the instructor: the person's side's, written after the instructor last read the thread (EVT-46).
        $readAt = self::moment($state['readMarks'][$key] ?? null);
        $unread = count(array_filter($messages, static fn (RegistrationMessage $message): bool => $message->writtenAs->isStudentSide() && ($readAt === null || $message->createdAt > $readAt)));
        $noShow = ($marks['noShow'] ?? false) === true;

        return new Registrant(
            id: PracticeIds::id(PracticeRoster::registrationId($key)),
            person: self::person($key),
            state: RegistrationState::Confirmed,
            toSign: self::toSign($state, $key),
            createdAt: null,
            guestCount: PracticeRoster::guests($key),
            passIssuedAt: null,
            photoUrl: $key === PracticeRoster::PHOTO ? $this->addresses->ofRegistration(PracticeIds::id(PracticeRoster::registrationId($key)), self::startsAt($state)) : null,
            attendance: match (true) {
                $in !== null => Attendance::Attended,
                $noShow => Attendance::NoShow,
                default => null,
            },
            checkIn: self::arrived($state, $key) === null ? null : $this->checkIn($state, $key),
            completedAt: $completed,
            notCompletedAt: self::moment($marks['notCompleted'] ?? null),
            completionNote: is_string($marks['note'] ?? null) ? $marks['note'] : null,
            notCompletedBefore: null,
            earnedCertifications: $completed === null ? [] : [self::certification()],
            noShow: $noShow,
            emailHint: MaskedEmail::of(PracticeRoster::ADDRESS),
            guardianOnRecord: $key === PracticeRoster::MINOR,
            record: self::sessionRecord(),
            pricingLevel: Reference::byId(PracticeIds::id(PracticeIds::PRICING_LEVEL), 'Standard'),
            messageCount: count($messages),
            lastMessageAt: $last,
            unreadMessageCount: $unread,
            lastMessageWrittenAs: $messages === [] ? null : $messages[0]->writtenAs,
            lastMessageExcerpt: $messages === [] ? null : RegistrationMessages::excerpt($messages[0]->text),
        );
    }

    /**
     * The check-ins at the class, as listSessionCheckIns answers them, each person who arrived.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     * @return list<CheckIn>
     */
    public function checkIns(array $state): array
    {
        $arrived = array_values(array_filter(self::onRoster($state), static fn (string $key): bool => self::arrived($state, $key) !== null));

        return array_map(fn (string $key): CheckIn => $this->checkIn($state, $key), $arrived);
    }

    /**
     * One person's check-in, as a check-in answers it.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     * @param  string  $key  A person who arrived.
     */
    public function checkIn(array $state, string $key): CheckIn
    {
        $marks = self::marks($state, $key);
        $credential = is_string($marks['credential'] ?? null) ? AccessCredentialType::tryFrom($marks['credential']) : null;

        return new CheckIn(
            PracticeIds::id(PracticeRoster::checkInId($key)),
            PracticeIds::id(PracticeRoster::registrationId($key)),
            self::person($key),
            PracticeRoster::guests($key),
            self::guestsPresent($state, $key),
            self::arrived($state, $key) ?? self::startsAt($state),
            self::in($state, $key),
            self::toSign($state, $key),
            ($marks['late'] ?? false) === true,
            ($marks['leftEarly'] ?? false) === true,
            $credential,
        );
    }

    /**
     * The walk-in codes made today and kept, newest first, as listWalkInCodes answers them.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     * @param  Person  $instructor  Who made them.
     * @return list<WalkInCode>
     */
    public function walkInCodes(array $state, Person $instructor): array
    {
        $codes = [];
        foreach (array_reverse(array_keys(is_array($state['walkInAt'] ?? null) ? $state['walkInAt'] : [])) as $number) {
            $codes[] = $this->walkInCode($state, $instructor, (int) $number, listed: true);
        }

        return $codes;
    }

    /**
     * One walk-in code: as its list gives it, with who made it and the registrations made with it, or as
     * making it answers it, with its secret.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     * @param  Person  $instructor  Who made it.
     * @param  int  $number  Which, from 1.
     * @param  bool  $listed  Whether as its list gives it; otherwise as making it answers it.
     */
    public function walkInCode(array $state, Person $instructor, int $number, bool $listed): WalkInCode
    {
        $newest = $number === (int) ($state['walkInNumber'] ?? 0);
        $status = $newest ? (WalkInCodeStatus::tryFrom((string) ($state['walkIn'] ?? '')) ?? WalkInCodeStatus::Ended) : WalkInCodeStatus::Ended;
        $made = self::moment($state['walkInAt'][$number] ?? null) ?? self::startsAt($state);
        $joined = $newest && $status === WalkInCodeStatus::Used;

        return new WalkInCode(
            id: PracticeIds::id(PracticeIds::numbered(PracticeIds::WALK_IN_CODE, $number)),
            sessionId: PracticeIds::id(PracticeIds::EVENT),
            createdAt: $made,
            expiresAt: $made->modify('+'.self::CODE_SECONDS.' seconds'),
            status: $status,
            secret: $listed ? null : self::secret('walkIn', $number),
            createdBy: $listed ? Reference::of($instructor) : null,
            registrations: $listed ? ($joined ? [new WalkInCodeRegistration(PracticeIds::id(PracticeRoster::registrationId(PracticeRoster::WALK_IN)), self::person(PracticeRoster::WALK_IN))] : []) : null,
        );
    }

    /**
     * The signature requests made today, newest first, as listSessionSignatureRequests answers them.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     * @param  Person  $instructor  Who made them.
     * @return list<SignatureRequest>
     */
    public function signatureRequests(array $state, Person $instructor): array
    {
        $requests = [];
        foreach (array_reverse(array_keys(is_array($state['requests'] ?? null) ? $state['requests'] : [])) as $number) {
            $requests[] = $this->signatureRequest($state, $instructor, (int) $number, withSecret: false);
        }

        return $requests;
    }

    /**
     * One signature request: as its list gives it, or as making it answers it, with its secret.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     * @param  Person  $instructor  Who made it.
     * @param  int  $number  Which, from 1.
     * @param  bool  $withSecret  Whether its secret is given, as making it answers it.
     */
    public function signatureRequest(array $state, Person $instructor, int $number, bool $withSecret): SignatureRequest
    {
        $request = $state['requests'][$number];
        $key = (string) $request['person'];
        $made = self::moment($request['at']) ?? self::startsAt($state);
        $signedAt = self::moment($request['signedAt'] ?? null);
        $newest = max([0, ...array_keys(array_filter($state['requests'], static fn (array $one): bool => $one['person'] === $key))]) === $number;
        $status = match (true) {
            $signedAt !== null => SignatureRequestStatus::Signed,
            $newest && self::moment($state['submitted'] ?? null) === null && self::waits($state, $key) => SignatureRequestStatus::Open,
            default => SignatureRequestStatus::Ended,
        };
        $email = $request['delivery'] === SignatureRequestDelivery::Email->value;
        $toSign = self::stillToSign($state, $key);

        return new SignatureRequest(
            id: PracticeIds::id(PracticeIds::numbered(PracticeIds::SIGNATURE, $number)),
            status: $status,
            expiresAt: $made->modify('+'.self::CODE_SECONDS.' seconds'),
            agreement: new SignatureRequestAgreement(PracticeIds::id(PracticeIds::DOCUMENT), 1, PracticeRoster::DOCUMENT, PracticeRoster::DOCUMENT_TEXT, DocumentBodyFormat::Markdown, null, []),
            forName: PracticeRoster::name($key),
            stillToSign: $toSign,
            signers: PracticeRoster::signers($key),
            session: new SignatureRequestSession(PracticeIds::id(PracticeIds::EVENT), PracticeRoster::TITLE, self::startsAt($state), self::toSign($state, $key)),
            place: null,
            secret: $withSecret ? self::secret('signing', $number) : null,
            checkInId: PracticeIds::id(PracticeRoster::checkInId($key)),
            delivery: $email ? SignatureRequestDelivery::Email : SignatureRequestDelivery::Code,
            createdBy: Reference::of($instructor),
            createdAt: $made,
            addressHint: $email ? MaskedEmail::of(($request['typed'] ?? false) === true ? 'typed@example.org' : PracticeRoster::ADDRESS) : null,
            addressTyped: ($request['typed'] ?? false) === true,
            signedAt: $signedAt,
            createdByIntegrationKey: null,
            record: self::sessionRecord(),
        );
    }

    /**
     * The instructor's time entry at the class, as a class paid by the hour has one from the outset: its start
     * once Start session is pressed, and its stop once End session or Submit attendance is.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     * @param  Person  $instructor  Whose entry.
     */
    public function timeEntry(array $state, Person $instructor): TimeEntry
    {
        $started = self::moment($state['started'] ?? null);
        $ended = self::moment($state['ended'] ?? null);
        $starts = self::startsAt($state);

        return new TimeEntry(PracticeIds::id(PracticeIds::EVENT), Reference::of($instructor), $starts, $starts->modify('+'.self::LENGTH.' seconds'), $started, $ended, null);
    }

    /**
     * The session's change requests, newest first, as listSessionChangeRequests answers them.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     * @param  Person  $instructor  Who asked them.
     * @return list<SessionChangeRequest>
     */
    public function changeRequests(array $state, Person $instructor): array
    {
        $requests = [];
        foreach (array_reverse(array_keys(is_array($state['changes'] ?? null) ? $state['changes'] : [])) as $number) {
            $requests[] = $this->changeRequest($state, $instructor, (int) $number);
        }

        return $requests;
    }

    /**
     * One change request.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     * @param  Person  $instructor  Who asked it.
     * @param  int  $number  Which, from 1.
     */
    public function changeRequest(array $state, Person $instructor, int $number): SessionChangeRequest
    {
        $change = $state['changes'][$number];
        $type = SessionChangeRequestType::from((string) $change['type']);
        $starts = is_string($change['startsAt'] ?? null) ? new \DateTimeImmutable($change['startsAt']) : self::startsAt($state);
        $ends = is_string($change['endsAt'] ?? null) ? new \DateTimeImmutable($change['endsAt']) : $starts->modify('+'.self::LENGTH.' seconds');

        return new SessionChangeRequest(
            id: PracticeIds::id(PracticeIds::numbered(PracticeIds::CHANGE, $number)),
            session: Reference::byId(PracticeIds::id(PracticeIds::EVENT), PracticeRoster::TITLE),
            requestedBy: Reference::of($instructor),
            type: $type,
            move: $type === SessionChangeRequestType::Move ? new SessionChangeRequestMove($starts, $ends, [new CalendarArea(self::area(), null, null)]) : null,
            reason: is_string($change['reason'] ?? null) ? $change['reason'] : null,
            state: SessionChangeRequestState::from((string) $change['state']),
            automatic: false,
            createdAt: self::moment($change['at']) ?? self::startsAt($state),
            decidedBy: self::moment($change['decided'] ?? null) === null ? null : Reference::of($instructor),
            decidedAt: self::moment($change['decided'] ?? null),
        );
    }

    /**
     * The messages about one person's registration, newest first, as listRegistrationMessages answers them:
     * the one Person who wrote to you wrote, and each reply the instructor sent today.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     * @param  string  $key  The person.
     * @param  ?Person  $instructor  Who replied; null where only the count matters.
     * @return list<RegistrationMessage>
     */
    public function messages(array $state, string $key, ?Person $instructor = null): array
    {
        $messages = [];
        if ($key === PracticeRoster::WROTE) {
            $messages[] = $this->message($key, 1, self::person($key), RegistrationMessageWrittenAs::Student, PracticeRoster::WRITTEN, self::startsAt($state)->modify('-1 day'));
        }
        foreach (is_array($state['messages'] ?? null) ? $state['messages'] : [] as $number => $sent) {
            if ($sent['person'] === $key) {
                $messages[] = $this->message($key, (int) $number, $instructor === null ? self::person($key) : Reference::of($instructor), RegistrationMessageWrittenAs::Instructor, (string) $sent['text'], self::moment($sent['at']) ?? self::startsAt($state));
            }
        }
        usort($messages, static fn (RegistrationMessage $one, RegistrationMessage $other): int => [$other->createdAt->getTimestamp(), $other->id->value] <=> [$one->createdAt->getTimestamp(), $one->id->value]);

        return $messages;
    }

    /**
     * The instructor's reimbursement requests on the class, newest first.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     * @param  Person  $instructor  Who asked them.
     * @return list<ReimbursementRequest>
     */
    public function reimbursements(array $state, Person $instructor): array
    {
        $requests = [];
        foreach (array_reverse(array_keys(is_array($state['reimbursements'] ?? null) ? $state['reimbursements'] : [])) as $number) {
            $requests[] = $this->reimbursement($state, $instructor, (int) $number);
        }

        return $requests;
    }

    /**
     * One reimbursement request.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     * @param  Person  $instructor  Who asked it.
     * @param  int  $number  Which, from 1.
     */
    public function reimbursement(array $state, Person $instructor, int $number): ReimbursementRequest
    {
        $asked = $state['reimbursements'][$number];
        $id = PracticeIds::id(PracticeIds::numbered(PracticeIds::REIMBURSEMENT, $number));
        $receipts = [];
        foreach (is_array($asked['receipts'] ?? null) ? $asked['receipts'] : [] as $index => [$width, $height]) {
            $receiptId = PracticeIds::id(PracticeIds::numbered(PracticeIds::NUMBERED_RECEIPT, $number * 10 + (int) $index + 1));
            $receipts[] = new ReimbursementReceipt($receiptId, $this->addresses->ofReimbursementReceipt($id, $receiptId), (int) $width, (int) $height);
        }
        $withdrawn = self::moment($asked['withdrawn'] ?? null);

        return new ReimbursementRequest(
            $id,
            Reference::of($instructor),
            Reference::byId(PracticeIds::id(PracticeIds::EVENT), PracticeRoster::TITLE),
            new Money((int) $asked['amount'], (string) $asked['currency']),
            (string) $asked['description'],
            ReimbursementMethod::from((string) $asked['method']),
            $receipts,
            $withdrawn === null ? ReimbursementRequestState::Waiting : ReimbursementRequestState::Withdrawn,
            self::moment($asked['at']) ?? self::startsAt($state),
            $withdrawn,
            null,
            null,
            null,
            null,
            false,
            false,
            null,
        );
    }

    /**
     * The class's program, as readProgram answers it to an instructor on its list.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     */
    public function program(array $state): Program
    {
        $opened = self::moment($state['opened']) ?? new \DateTimeImmutable;

        return new Program(
            id: PracticeIds::id(PracticeIds::PROGRAM),
            name: PracticeRoster::TITLE,
            type: ProgramType::ClassProgram,
            agreementsAsked: true,
            registration: SessionRegistration::Here,
            categories: [],
            whoCanCome: self::whoCanCome(),
            description: $this->description($state),
            descriptionText: MarkdownText::plain($this->description($state)),
            pricingLevels: [$this->pricingLevel(null)],
            lengthSeconds: self::LENGTH,
            seats: self::SEATS,
            rosterType: 'standard',
            rosterTypeDeclared: true,
            rosterScope: RosterScope::Registered,
            instructorEditableFields: [],
            grantedCertifications: [self::certification()],
            refreshedCertifications: [],
            requiredCertifications: [],
            needsMoreInstructors: false,
            lastSession: new SessionSummary(PracticeIds::id(PracticeIds::EVENT), PracticeRoster::TITLE, self::startsAt($state)),
            yours: new ProgramYours(null, false, null, new ProgramYoursInstructor(true), null, false),
            demand: new ProgramDemand(0, 0, 0, ['monday' => 0, 'tuesday' => 0, 'wednesday' => 0, 'thursday' => 0, 'friday' => 0, 'saturday' => 0, 'sunday' => 0], ['morning' => 0, 'afternoon' => 0, 'evening' => 0], 0, 1, 0, 0, false, false),
            createdAt: $opened,
            updatedAt: self::moment($state['program']['at'] ?? null) ?? $opened,
            documents: [],
            record: self::programRecord(),
            itemIds: [],
            pricingLevelChangeAllowed: false,
            keepsMaterialsFee: null,
            reviewsAsked: null,
            effectiveReviewsAsked: false,
            sessionReviewPictures: [],
            effectiveTerms: self::effectiveTerms(),
        );
    }

    /**
     * The practice session's terms in force: registration closes at the start, a cancel gives back everything
     * until a day before, nobody changes their pricing level and the materials fee is given back; with the
     * moments they fall on where its start is given, as the session's answer gives them.
     *
     * @param  ?\DateTimeImmutable  $starts  The session's start; null for its program, which gives no moments.
     */
    private static function effectiveTerms(?\DateTimeImmutable $starts = null): EffectiveTerms
    {
        return new EffectiveTerms(0, false, 24, 0, false, null, $starts?->modify('-24 hours'), $starts);
    }

    /**
     * The people on the roster, in the order they registered: everyone, Walk-in Person once they joined.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     * @return list<string>
     */
    public static function onRoster(array $state): array
    {
        return array_values(array_filter(PracticeRoster::keys(), static fn (string $key): bool => $key !== PracticeRoster::WALK_IN || ($state['joined'] ?? false) === true));
    }

    /**
     * When a person was checked in; null while they are not, waiting to sign included.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     * @param  string  $key  The person.
     */
    public static function in(array $state, string $key): ?\DateTimeImmutable
    {
        return self::moment(self::marks($state, $key)['in'] ?? null);
    }

    /**
     * When a person arrived, checked in or waiting to sign; null while they did not.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     * @param  string  $key  The person.
     */
    public static function arrived(array $state, string $key): ?\DateTimeImmutable
    {
        return self::moment(self::marks($state, $key)['arrived'] ?? null);
    }

    /**
     * Whether a person arrived and waits to sign.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     * @param  string  $key  The person.
     */
    public static function waits(array $state, string $key): bool
    {
        return self::arrived($state, $key) !== null && self::in($state, $key) === null;
    }

    /**
     * Who still signs the class's document for a person now: none once they signed it.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     * @param  string  $key  The person.
     * @return list<AgreementSigner>
     */
    public static function stillToSign(array $state, string $key): array
    {
        return (self::marks($state, $key)['signed'] ?? false) === true ? [] : PracticeRoster::stillToSign($key);
    }

    /**
     * When the session started: minutes before the class was first read today.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     */
    public static function startsAt(array $state): \DateTimeImmutable
    {
        return (self::moment($state['opened'] ?? null) ?? new \DateTimeImmutable)->modify('-'.self::STARTED_BEFORE.' seconds');
    }

    /**
     * A moment kept as seconds, or null.
     *
     * @param  int|string|bool|array<mixed>|null  $kept  The seconds since the epoch, an int; null, or anything else of the state, for none.
     */
    public static function moment(mixed $kept): ?\DateTimeImmutable
    {
        return is_int($kept) ? new \DateTimeImmutable('@'.$kept) : null;
    }

    /**
     * A person's marks.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     * @param  string  $key  The person.
     * @return array<string, mixed>
     */
    public static function marks(array $state, string $key): array
    {
        $marks = $state['people'][$key] ?? null;

        return is_array($marks) ? $marks : [];
    }

    /**
     * The change request that waits; null where none does.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     * @return ?array{id: string, type: SessionChangeRequestType, number: int}
     */
    public static function pendingChange(array $state): ?array
    {
        foreach (is_array($state['changes'] ?? null) ? $state['changes'] : [] as $number => $change) {
            if ($change['state'] === SessionChangeRequestState::Pending->value) {
                return ['id' => PracticeIds::numbered(PracticeIds::CHANGE, (int) $number), 'type' => SessionChangeRequestType::from((string) $change['type']), 'number' => (int) $number];
            }
        }

        return null;
    }

    /**
     * The roster photo of Person with a photo: a drawing kept with the server's own files, of no person.
     */
    public static function photoPath(): string
    {
        return dirname(__DIR__, 4).'/resources/practice/rosterPhoto.png';
    }

    /**
     * A person, as a mention names them: a made-up person with a row key no row has.
     *
     * @param  string  $key  The person.
     */
    public static function person(string $key): Reference
    {
        $person = new Person;
        $person->id = PracticeRoster::rowKey($key);
        $person->public_id = PracticeRoster::personId($key);
        $person->display_name = PracticeRoster::name($key);

        return Reference::of($person, [VisibilityClass::Profile]);
    }

    /**
     * The class as a record the answer writer judges a field for: made in memory, never saved.
     */
    public static function sessionRecord(): Session
    {
        $session = new Session;
        $session->public_id = PracticeIds::EVENT;

        return $session;
    }

    /**
     * A person's registration as a record the answer writer judges a field for: made in memory, never saved.
     *
     * @param  string  $key  The person.
     */
    public static function registrationRecord(string $key): Registration
    {
        $registration = new Registration;
        $registration->public_id = PracticeRoster::registrationId($key);

        return $registration;
    }

    /**
     * The program as a record the answer writer judges a field for: made in memory, never saved.
     */
    public static function programRecord(): ProgramRecord
    {
        $program = new ProgramRecord;
        $program->public_id = PracticeIds::PROGRAM;

        return $program;
    }

    /**
     * One message about a registration.
     *
     * @param  string  $key  The person.
     * @param  int  $number  Which, from 1.
     * @param  Reference  $writtenBy  Who wrote it.
     * @param  RegistrationMessageWrittenAs  $as  As whom.
     * @param  string  $text  What it says.
     * @param  \DateTimeImmutable  $at  When.
     */
    private function message(string $key, int $number, Reference $writtenBy, RegistrationMessageWrittenAs $as, string $text, \DateTimeImmutable $at): RegistrationMessage
    {
        return new RegistrationMessage(
            id: PracticeIds::id(PracticeIds::numbered(PracticeIds::MESSAGE, $number)),
            registrationId: PracticeIds::id(PracticeRoster::registrationId($key)),
            writtenBy: $writtenBy,
            writtenByIntegrationKey: null,
            writtenAs: $as,
            arrivedBy: RegistrationMessageArrivedBy::Portal,
            text: $text,
            attachmentsDropped: 0,
            createdAt: $at,
            deliveries: null,
            personId: PracticeIds::id(PracticeRoster::personId($key)),
            record: self::registrationRecord($key),
        );
    }

    /**
     * What a person still has to sign of the class's document, as the roster and a check-in say it.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     * @param  string  $key  The person.
     * @return list<CheckInToSign>
     */
    private static function toSign(array $state, string $key): array
    {
        $still = self::stillToSign($state, $key);

        return $still === [] ? [] : [new CheckInToSign(PracticeIds::id(PracticeIds::DOCUMENT), PracticeRoster::DOCUMENT, $still, PracticeRoster::signers($key))];
    }

    /**
     * How many guests came with a person checked in: those they bring, or as many as the instructor set.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     * @param  string  $key  The person.
     */
    private static function guestsPresent(array $state, string $key): int
    {
        $set = self::marks($state, $key)['guestsPresent'] ?? null;

        return is_int($set) ? $set : PracticeRoster::guests($key);
    }

    /**
     * The program's description: as the instructor changed it today, or its own.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     */
    private function description(array $state): string
    {
        $changed = $state['program']['description'] ?? null;

        return is_string($changed) ? $changed : PracticeRoster::DESCRIPTION;
    }

    /**
     * Who can come: everyone, at every age, alone.
     */
    private static function whoCanCome(): WhoCanCome
    {
        return new WhoCanCome(ProgramAudience::Everyone, [new WhoCanComeLine(0, null, AgeLine::Alone)]);
    }

    /**
     * The one pricing level: free.
     *
     * @param  ?bool  $soldOut  Whether it is sold out, as a session's level says; null for a program's, which says nothing of it.
     */
    private function pricingLevel(?bool $soldOut): PricingLevel
    {
        return new PricingLevel(PracticeIds::id(PracticeIds::PRICING_LEVEL), null, null, $this->free(), null, null, null, false, $soldOut);
    }

    /**
     * Nothing, in the organization's currency.
     */
    private function free(): Money
    {
        return new Money(0, $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY));
    }

    /**
     * The place, as a mention names it.
     */
    private static function area(): Reference
    {
        return Reference::byId(PracticeIds::id(PracticeIds::AREA), PracticeRoster::AREA);
    }

    /**
     * The certification, as a mention names it.
     */
    private static function certification(): Reference
    {
        return Reference::byId(PracticeIds::id(PracticeIds::CERTIFICATION), PracticeRoster::CERTIFICATION);
    }

    /**
     * The secret of a practice code: words, with no address of a real code in them, which nobody can use.
     *
     * @param  string  $what  Which code.
     * @param  int  $number  Which, from 1.
     */
    private static function secret(string $what, int $number): string
    {
        return PracticeIds::PREFIX.'-'.$what.'-'.$number;
    }

    /**
     * The day a moment falls on where the organization is.
     *
     * @param  \DateTimeImmutable  $moment  The moment.
     */
    private function dayOf(\DateTimeImmutable $moment): string
    {
        return $this->days->dayOf($moment);
    }
}
