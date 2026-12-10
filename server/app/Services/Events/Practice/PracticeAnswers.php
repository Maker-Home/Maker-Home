<?php

declare(strict_types=1);

namespace App\Services\Events\Practice;

use App\Contracts\SettingsReader;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Agreements\AgreementSigner;
use App\Enums\Broadcasts\BroadcastChannel;
use App\Enums\Broadcasts\BroadcastStatus;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Courses\RosterScope;
use App\Enums\Documents\DocumentBodyFormat;
use App\Enums\EventChangeRequests\EventChangeRequestState;
use App\Enums\EventChangeRequests\EventChangeRequestType;
use App\Enums\EventGround\AgeLine;
use App\Enums\EventGround\Attendance;
use App\Enums\EventGround\RegistrationState;
use App\Enums\Events\EventAudience;
use App\Enums\Events\EventPlaceType;
use App\Enums\Events\EventPriceFor;
use App\Enums\Events\EventRegistration;
use App\Enums\Events\EventSeatsStanding;
use App\Enums\Events\EventType;
use App\Enums\Events\WaitlistMode;
use App\Enums\Registrations\EventWalkInCodeStatus;
use App\Enums\Registrations\RegistrationMessageArrivedBy;
use App\Enums\Registrations\RegistrationMessageWrittenAs;
use App\Enums\Registrations\SignatureRequestDelivery;
use App\Enums\Registrations\SignatureRequestStatus;
use App\Enums\Reimbursements\ReimbursementMethod;
use App\Enums\Reimbursements\ReimbursementRequestState;
use App\Http\Resources\Broadcasts\Broadcast;
use App\Http\Resources\Broadcasts\BroadcastChannelResults;
use App\Http\Resources\Broadcasts\BroadcastLongVersion;
use App\Http\Resources\Broadcasts\BroadcastRecipientCount;
use App\Http\Resources\Calendar\CalendarEvent;
use App\Http\Resources\Calendar\CalendarInstructor;
use App\Http\Resources\Calendar\CalendarMeeting;
use App\Http\Resources\Calendar\CalendarMissing;
use App\Http\Resources\Calendar\CalendarNamed;
use App\Http\Resources\Calendar\CalendarPlace;
use App\Http\Resources\Calendar\CalendarSeats;
use App\Http\Resources\Calendar\CalendarTerms;
use App\Http\Resources\Calendar\CalendarToSign;
use App\Http\Resources\Calendar\CalendarYours;
use App\Http\Resources\Calendar\MeetingArea;
use App\Http\Resources\ClassRequests\ClassSummary;
use App\Http\Resources\Courses\Course;
use App\Http\Resources\Courses\CourseDemand;
use App\Http\Resources\Courses\CourseYours;
use App\Http\Resources\Courses\CourseYoursInstructor;
use App\Http\Resources\Courses\WhoCanCome;
use App\Http\Resources\Courses\WhoCanComeLine;
use App\Http\Resources\EventChangeRequests\EventChangeRequest;
use App\Http\Resources\EventChangeRequests\EventChangeRequestMeeting;
use App\Http\Resources\EventChangeRequests\EventChangeRequestMove;
use App\Http\Resources\EventChangeRequests\PendingChangeRequest;
use App\Http\Resources\Events\EventLink;
use App\Http\Resources\Events\PricingLevel;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Reference;
use App\Http\Resources\Registrations\CheckInToSign;
use App\Http\Resources\Registrations\EventCheckIn;
use App\Http\Resources\Registrations\EventWalkInCode;
use App\Http\Resources\Registrations\EventWalkInCodeRegistration;
use App\Http\Resources\Registrations\Registrant;
use App\Http\Resources\Registrations\RegistrationMessage;
use App\Http\Resources\Registrations\SignatureRequest;
use App\Http\Resources\Registrations\SignatureRequestAgreement;
use App\Http\Resources\Registrations\SignatureRequestEvent;
use App\Http\Resources\Reimbursements\ReimbursementReceipt;
use App\Http\Resources\Reimbursements\ReimbursementRequest;
use App\Http\Resources\TimeEntries\TimeEntry;
use App\Models\Courses\Course as CourseRecord;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Events\EventAnswers;
use App\Services\Events\EventDays;
use App\Services\Registrations\RegistrationChecks;
use App\Support\Events\PracticeIds;
use App\Support\Files\PictureAddresses;
use App\Support\People\MaskedEmail;
use App\Support\System\SystemSettings;

/**
 * The practice class's records as the API answers them (docs/design.md EVT-48), built from what was pressed
 * ({@see PracticeState}) in the resource classes the real operations answer with, so a client draws them with
 * the code it draws any class with. Every field is the one an instructor of a real class is given; the answer
 * writer then gives the caller what the practice class's instructor may see ({@see PracticeWriter}). Each person
 * and record is made in memory only, with a row key no row of the database has, and is never saved.
 */
final readonly class PracticeAnswers
{
    /** How long before the class was first read today its one meeting started, in seconds. */
    public const int STARTED_BEFORE = 600;

    /** How long the meeting lasts, in seconds. */
    public const int LENGTH = 7200;

    /** How many seats the class has. */
    private const int SEATS = 12;

    /** How long a code shown lasts, in seconds, as an event walk-in code and a code to sign do. */
    public const int CODE_SECONDS = 600;

    /** The size of the roster photo, a square, in pixels. */
    public const int PHOTO_PIXELS = 240;

    /**
     * @param  PictureAddresses  $addresses  The address of a roster photo and a receipt.
     * @param  SettingsReader  $settings  The organization's currency.
     * @param  EventDays  $days  The organization's days.
     */
    public function __construct(
        private PictureAddresses $addresses,
        private SettingsReader $settings,
        private EventDays $days,
    ) {}

    /**
     * The class, as readEvent answers it to its instructor.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     * @param  Person  $instructor  Who is calling, who teaches it.
     * @param  \DateTimeImmutable  $now  Now.
     */
    public function event(array $state, Person $instructor, \DateTimeImmutable $now): CalendarEvent
    {
        $starts = self::startsAt($state);
        $submitted = self::moment($state['submitted'] ?? null);
        $people = self::onRoster($state);
        $agreements = [new CalendarToSign(PracticeIds::id(PracticeIds::DOCUMENT), 1, PracticeRoster::DOCUMENT)];
        $ask = EventAnswers::agreementsAsk($agreements);
        $closed = RegistrationChecks::closed();
        $change = self::pendingChange($state);

        return new CalendarEvent(
            id: PracticeIds::id(PracticeIds::EVENT),
            title: PracticeRoster::TITLE,
            whoCanCome: self::whoCanCome(),
            meetings: [$this->meeting($state)],
            whole: true,
            description: $this->description($state),
            type: EventType::ClassOfCourse,
            course: new CalendarNamed(PracticeIds::COURSE, PracticeRoster::TITLE),
            categories: [],
            place: new CalendarPlace(EventPlaceType::Area, self::area(), null, null),
            registration: EventRegistration::Here,
            seats: new CalendarSeats(self::SEATS, self::SEATS - count($people), EventSeatsStanding::Many),
            pricingLevels: [$this->pricingLevel(false)],
            priceFor: EventPriceFor::Member,
            lowestPrice: $this->free(),
            severalPricingLevels: false,
            asks: $ask === null ? [] : [$ask],
            agreementsAsked: true,
            agreements: $agreements,
            dateOfBirthAsked: false,
            over: $now >= $starts->modify('+'.self::LENGTH.' seconds'),
            started: $now >= $starts,
            terms: new CalendarTerms(24, 0, $starts->modify('-24 hours'), $starts, 0),
            yours: new CalendarYours(
                registration: null,
                mayRegister: false,
                missing: new CalendarMissing($closed->code, $closed->message),
                toSign: [],
                paymentUnderWay: false,
                waitlistEntry: null,
                mayTakeAttendance: $submitted === null,
                maySubmitAttendance: $submitted === null,
                mayMoveOrCancel: false,
                mayMessage: true,
                maySetLinks: true,
                others: [],
            ),
            guestLimit: PracticeRoster::guests(PracticeRoster::GUESTS),
            requiredCertifications: [],
            grantedCertifications: [self::certification()],
            waitlistMode: WaitlistMode::Everyone,
            instructors: [new CalendarInstructor($instructor->publicId(), $instructor->display_name, null)],
            registeredCount: count($people),
            registeredGuestCount: array_sum(array_map(static fn (string $key): int => PracticeRoster::guests($key), $people)),
            rosterType: 'standard',
            attendanceSubmittedAt: $submitted,
            pendingChangeRequest: $change === null ? null : new PendingChangeRequest(PracticeIds::id($change['id']), $change['type']),
            documents: [],
            links: array_values(array_map(static fn (array $link): EventLink => new EventLink((string) $link['title'], (string) $link['address']), is_array($state['links'] ?? null) ? $state['links'] : [])),
            inRun: false,
            itemIds: [],
            keepsMaterialsFee: false,
        );
    }

    /**
     * The class's one meeting, with its counts.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     */
    public function meeting(array $state): CalendarMeeting
    {
        $starts = self::startsAt($state);
        $here = array_values(array_filter(self::onRoster($state), static fn (string $key): bool => self::in($state, $key) !== null));

        return new CalendarMeeting(
            PracticeIds::id(PracticeIds::MEETING),
            $starts,
            $starts->modify('+'.self::LENGTH.' seconds'),
            $this->dayOf($starts),
            count($here),
            count(array_filter(self::onRoster($state), static fn (string $key): bool => ($state['people'][$key]['noShow'] ?? false) === true)),
            array_sum(array_map(static fn (string $key): int => self::guestsPresent($state, $key), $here)),
            [new MeetingArea(self::area(), null, null)],
        );
    }

    /**
     * The roster, as listEventRegistrations answers it, the first registered first.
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
        $noShow = ($marks['noShow'] ?? false) === true;

        return new Registrant(
            id: PracticeIds::id(PracticeRoster::registrationId($key)),
            person: self::person($key),
            state: RegistrationState::Confirmed,
            toSign: self::toSign($state, $key),
            createdAt: null,
            guestCount: PracticeRoster::guests($key),
            passIssuedAt: null,
            photoUrl: $key === PracticeRoster::PHOTO ? $this->addresses->ofEventRegistration(PracticeIds::id(PracticeRoster::registrationId($key)), self::startsAt($state)) : null,
            attendance: match (true) {
                $in !== null => Attendance::Attended,
                $noShow => Attendance::NoShow,
                default => null,
            },
            checkedInAt: $in,
            completedAt: $completed,
            notCompletedAt: self::moment($marks['notCompleted'] ?? null),
            completionNote: is_string($marks['note'] ?? null) ? $marks['note'] : null,
            notCompletedBefore: null,
            earnedCertifications: $completed === null ? [] : [self::certification()],
            noShowMeetingIds: $noShow ? [PracticeIds::id(PracticeIds::MEETING)] : [],
            emailHint: MaskedEmail::of(PracticeRoster::ADDRESS),
            guardianOnRecord: $key === PracticeRoster::MINOR,
            record: self::eventRecord(),
            pricingLevel: Reference::byId(PracticeIds::id(PracticeIds::PRICING_LEVEL), 'Standard'),
            messageCount: count($messages),
            lastMessageAt: $last,
        );
    }

    /**
     * The check-ins at the meeting, as listEventCheckIns answers them, each person who arrived.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     * @return list<EventCheckIn>
     */
    public function checkIns(array $state): array
    {
        $arrived = array_values(array_filter(self::onRoster($state), static fn (string $key): bool => self::arrived($state, $key) !== null));

        return array_map(fn (string $key): EventCheckIn => $this->checkIn($state, $key), $arrived);
    }

    /**
     * One person's check-in, as a check-in answers it.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     * @param  string  $key  A person who arrived.
     */
    public function checkIn(array $state, string $key): EventCheckIn
    {
        $marks = self::marks($state, $key);
        $credential = is_string($marks['credential'] ?? null) ? AccessCredentialType::tryFrom($marks['credential']) : null;

        return new EventCheckIn(
            PracticeIds::id(PracticeRoster::checkInId($key)),
            PracticeIds::id(PracticeIds::MEETING),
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
     * The event walk-in codes made today and kept, newest first, as listEventWalkInCodes answers them.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     * @param  Person  $instructor  Who made them.
     * @return list<EventWalkInCode>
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
     * One event walk-in code: as its list gives it, with who made it and the registrations made with it, or as
     * making it answers it, with its secret.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     * @param  Person  $instructor  Who made it.
     * @param  int  $number  Which, from 1.
     * @param  bool  $listed  Whether as its list gives it; otherwise as making it answers it.
     */
    public function walkInCode(array $state, Person $instructor, int $number, bool $listed): EventWalkInCode
    {
        $newest = $number === (int) ($state['walkInNumber'] ?? 0);
        $status = $newest ? (EventWalkInCodeStatus::tryFrom((string) ($state['walkIn'] ?? '')) ?? EventWalkInCodeStatus::Ended) : EventWalkInCodeStatus::Ended;
        $made = self::moment($state['walkInAt'][$number] ?? null) ?? self::startsAt($state);
        $joined = $newest && $status === EventWalkInCodeStatus::Used;

        return new EventWalkInCode(
            id: PracticeIds::id(PracticeIds::numbered('WalkInCode', $number)),
            eventId: PracticeIds::id(PracticeIds::EVENT),
            createdAt: $made,
            expiresAt: $made->modify('+'.self::CODE_SECONDS.' seconds'),
            status: $status,
            secret: $listed ? null : self::secret('walkIn', $number),
            createdBy: $listed ? Reference::of($instructor) : null,
            registrations: $listed ? ($joined ? [new EventWalkInCodeRegistration(PracticeIds::id(PracticeRoster::registrationId(PracticeRoster::WALK_IN)), self::person(PracticeRoster::WALK_IN))] : []) : null,
        );
    }

    /**
     * The signature requests made today, newest first, as listEventSignatureRequests answers them.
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
            id: PracticeIds::id(PracticeIds::numbered('Signature', $number)),
            status: $status,
            expiresAt: $made->modify('+'.self::CODE_SECONDS.' seconds'),
            agreement: new SignatureRequestAgreement(PracticeIds::id(PracticeIds::DOCUMENT), 1, PracticeRoster::DOCUMENT, PracticeRoster::DOCUMENT_TEXT, DocumentBodyFormat::Markdown, null, []),
            forName: PracticeRoster::name($key),
            stillToSign: $toSign,
            signers: PracticeRoster::signers($key),
            event: new SignatureRequestEvent(PracticeIds::id(PracticeIds::EVENT), PracticeRoster::TITLE, self::startsAt($state), self::toSign($state, $key)),
            place: null,
            secret: $withSecret ? self::secret('signing', $number) : null,
            eventCheckInId: PracticeIds::id(PracticeRoster::checkInId($key)),
            delivery: $email ? SignatureRequestDelivery::Email : SignatureRequestDelivery::Code,
            createdBy: Reference::of($instructor),
            createdAt: $made,
            addressHint: $email ? MaskedEmail::of(($request['typed'] ?? false) === true ? 'typed@example.org' : PracticeRoster::ADDRESS) : null,
            addressTyped: ($request['typed'] ?? false) === true,
            signedAt: $signedAt,
            createdByIntegrationKey: null,
            record: self::eventRecord(),
        );
    }

    /**
     * The instructor's time entry at the meeting, as a class paid by the hour has one from the outset: its start
     * once Start class is pressed, and its stop once End class or Submit attendance is.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     * @param  Person  $instructor  Whose entry.
     */
    public function timeEntry(array $state, Person $instructor): TimeEntry
    {
        $started = self::moment($state['started'] ?? null);
        $ended = self::moment($state['ended'] ?? null);
        $starts = self::startsAt($state);

        return new TimeEntry(PracticeIds::id(PracticeIds::EVENT), PracticeIds::id(PracticeIds::MEETING), Reference::of($instructor), $starts, $starts->modify('+'.self::LENGTH.' seconds'), $started, $ended, null);
    }

    /**
     * The class's change requests, newest first, as listEventChangeRequests answers them.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     * @param  Person  $instructor  Who asked them.
     * @return list<EventChangeRequest>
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
    public function changeRequest(array $state, Person $instructor, int $number): EventChangeRequest
    {
        $change = $state['changes'][$number];
        $type = EventChangeRequestType::from((string) $change['type']);
        $meetings = is_array($change['meetings'] ?? null) ? $change['meetings'] : [];

        return new EventChangeRequest(
            id: PracticeIds::id(PracticeIds::numbered('Change', $number)),
            event: Reference::byId(PracticeIds::id(PracticeIds::EVENT), PracticeRoster::TITLE),
            requestedBy: Reference::of($instructor),
            type: $type,
            move: $type === EventChangeRequestType::Move ? new EventChangeRequestMove(array_values(array_map(
                static fn (array $meeting): EventChangeRequestMeeting => new EventChangeRequestMeeting(
                    is_string($meeting['id'] ?? null) ? $meeting['id'] : null,
                    new \DateTimeImmutable((string) $meeting['startsAt']),
                    is_string($meeting['endsAt'] ?? null) ? new \DateTimeImmutable($meeting['endsAt']) : null,
                    [],
                ),
                $meetings,
            ))) : null,
            reason: is_string($change['reason'] ?? null) ? $change['reason'] : null,
            state: EventChangeRequestState::from((string) $change['state']),
            automatic: false,
            createdAt: self::moment($change['at']) ?? self::startsAt($state),
            decidedBy: self::moment($change['decided'] ?? null) === null ? null : Reference::of($instructor),
            decidedAt: self::moment($change['decided'] ?? null),
        );
    }

    /**
     * The messages about one person's registration, newest first, as listEventRegistrationMessages answers them:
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
     * A broadcast Message the class made, which sends nothing.
     *
     * @param  array<string, mixed>  $sent  Its subject and body, and when it was sent.
     * @param  int  $number  Which, from 1.
     * @param  Person  $instructor  Who sent it.
     * @param  int  $recipients  How many people it would reach.
     */
    public function broadcast(array $sent, int $number, Person $instructor, int $recipients): Broadcast
    {
        $at = self::moment($sent['at']) ?? new \DateTimeImmutable;

        return new Broadcast(
            id: PracticeIds::id(PracticeIds::numbered('Broadcast', $number)),
            name: (string) $sent['subject'],
            status: BroadcastStatus::Scheduled,
            channels: [BroadcastChannel::Email],
            longVersion: new BroadcastLongVersion((string) $sent['subject'], (string) $sent['body']),
            shortVersion: null,
            lists: [],
            sharedPlaces: [],
            sendAt: $at,
            sendOrderedBy: Reference::of($instructor),
            sendOrderedByIntegrationKey: null,
            startedAt: null,
            finishedAt: null,
            canceledAt: null,
            results: [new BroadcastChannelResults(BroadcastChannel::Email, 0, 0, 0, 0, 0, 0, 0, 0)],
            createdAt: $at,
            recipientCounts: [new BroadcastRecipientCount(BroadcastChannel::Email, $recipients)],
        );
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
        $id = PracticeIds::id(PracticeIds::numbered('Reimburse', $number));
        $receipts = [];
        foreach (is_array($asked['receipts'] ?? null) ? $asked['receipts'] : [] as $index => [$width, $height]) {
            $receiptId = PracticeIds::id(PracticeIds::numbered('Receipt', $number * 10 + (int) $index + 1));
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
     * The class's course, as readCourse answers it to an instructor on its list.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     */
    public function course(array $state): Course
    {
        $opened = self::moment($state['opened']) ?? new \DateTimeImmutable;

        return new Course(
            id: PracticeIds::id(PracticeIds::COURSE),
            name: PracticeRoster::TITLE,
            whole: true,
            categories: [],
            whoCanCome: self::whoCanCome(),
            description: $this->description($state),
            pricingLevels: [$this->pricingLevel(null)],
            lengthSeconds: self::LENGTH,
            seats: self::SEATS,
            agreementsAsked: true,
            rosterType: 'standard',
            rosterTypeDeclared: true,
            rosterScope: RosterScope::Registered,
            instructorEditableFields: [],
            grantedCertifications: [self::certification()],
            refreshedCertifications: [],
            requiredCertifications: [],
            needsMoreInstructors: false,
            lastClass: new ClassSummary(PracticeIds::id(PracticeIds::EVENT), PracticeRoster::TITLE, self::startsAt($state)),
            yours: new CourseYours(null, false, null, new CourseYoursInstructor(true), null, false),
            demand: new CourseDemand(0, 0, 0, ['monday' => 0, 'tuesday' => 0, 'wednesday' => 0, 'thursday' => 0, 'friday' => 0, 'saturday' => 0, 'sunday' => 0], ['morning' => 0, 'afternoon' => 0, 'evening' => 0], 0, 1, 0, 0, false, false),
            createdAt: $opened,
            updatedAt: self::moment($state['course']['at'] ?? null) ?? $opened,
            documents: [],
            record: self::courseRecord(),
            itemIds: [],
            keepsMaterialsFee: false,
            classReviewsAsked: false,
            classReviewPictures: [],
        );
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
     * When the class's meeting started: minutes before the class was first read today.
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
     * @return ?array{id: string, type: EventChangeRequestType, number: int}
     */
    public static function pendingChange(array $state): ?array
    {
        foreach (is_array($state['changes'] ?? null) ? $state['changes'] : [] as $number => $change) {
            if ($change['state'] === EventChangeRequestState::Pending->value) {
                return ['id' => PracticeIds::numbered('Change', (int) $number), 'type' => EventChangeRequestType::from((string) $change['type']), 'number' => (int) $number];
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
    public static function eventRecord(): Event
    {
        $event = new Event;
        $event->public_id = PracticeIds::EVENT;

        return $event;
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
     * The course as a record the answer writer judges a field for: made in memory, never saved.
     */
    public static function courseRecord(): CourseRecord
    {
        $course = new CourseRecord;
        $course->public_id = PracticeIds::COURSE;

        return $course;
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
            id: PracticeIds::id(PracticeIds::numbered('Message', $number)),
            eventRegistrationId: PracticeIds::id(PracticeRoster::registrationId($key)),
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
     * The course's description: as the instructor changed it today, or its own.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     */
    private function description(array $state): string
    {
        $changed = $state['course']['description'] ?? null;

        return is_string($changed) ? $changed : PracticeRoster::DESCRIPTION;
    }

    /**
     * Who can come: everyone, at every age, alone.
     */
    private static function whoCanCome(): WhoCanCome
    {
        return new WhoCanCome(EventAudience::Everyone, [new WhoCanComeLine(0, null, AgeLine::Alone)]);
    }

    /**
     * The one pricing level: free.
     *
     * @param  ?bool  $soldOut  Whether it is sold out, as an event's level says; null for a course's, which says nothing of it.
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
