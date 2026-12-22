<?php

declare(strict_types=1);

namespace App\Services\Sessions\Practice;

use App\Contracts\People\PersonRepository;
use App\Contracts\RateLimits\MadeLimit;
use App\Contracts\SettingsReader;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Files\StoredFileType;
use App\Enums\Registrations\CredentialNotAcceptedReason;
use App\Enums\Registrations\SignatureRequestDelivery;
use App\Enums\SessionChangeRequests\SessionChangeRequestState;
use App\Enums\SessionChangeRequests\SessionChangeRequestType;
use App\Enums\Sessions\CompletionStatus;
use App\Enums\Sessions\SessionInclude;
use App\Http\Resources\Calendar\Session as SessionResource;
use App\Http\Resources\Hardware\CheckInTabletList;
use App\Http\Resources\Registrations\CheckInList;
use App\Http\Resources\Registrations\RegistrantList;
use App\Http\Resources\Registrations\RegistrationMessage;
use App\Http\Resources\Registrations\SignatureRequestList;
use App\Http\Resources\Registrations\WalkInCodeList;
use App\Http\Resources\Reimbursements\ReimbursementRequestList;
use App\Http\Resources\SessionChangeRequests\SessionChangeRequestList;
use App\Http\Resources\Sessions\SessionMessageSent;
use App\Http\Resources\TimeEntries\TimeEntryList;
use App\Models\People\Person;
use App\Services\Registrations\CheckIns;
use App\Services\Registrations\CheckInScans;
use App\Services\Registrations\Completions;
use App\Services\Registrations\RegistrationMessages;
use App\Services\Registrations\SignatureRequestEmails;
use App\Services\Registrations\SignatureRequests;
use App\Services\SessionChangeRequests\SessionChangeRequests;
use App\Services\Sessions\SessionDays;
use App\Services\Sessions\SessionRepository;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\Files\OpenedFile;
use App\Support\Files\StoredFileDownload;
use App\Support\Includes\Included;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationSettings;
use App\Support\Sessions\PracticeIds;
use Illuminate\Http\Response;

/**
 * The one place the practice session is answered (docs/design.md EVT-48): each operation the teacher card makes
 * on a class, by its id, with the same inputs as on a real class, the input checked by the operation's own form
 * request first. A read answers what was pressed ({@see PracticeState}) in the real resource classes
 * ({@see PracticeResources}); a write changes what was pressed, under the lock on the person, and answers as the
 * real operation does, with the real refusal for the same state, in the real words. A write runs no service of
 * the system, touches no record, charges nothing, grants nothing, sends nothing and announces nothing. An
 * operation the card does not make on a class is answered null, which the step that answers the practice session
 * answers as an id that names nothing.
 *
 * Each press but a code's own moves the class on as nobody scanning a practice code would: a walk-in
 * code open is paid for, then its person, Walk-in Person, is on the roster, and a code made after runs out; a
 * code to sign, or a link sent, is signed, and its person, where they wait, is checked in then.
 *
 * A scan reads no code: each gives the next of the card's answers, then round again: Sample Person checked
 * in, Sample Person already checked in, Person yet to sign arriving and waiting to sign, a pass of another
 * class, a registration canceled, a person not registered with the walk-in offer, and a code not known.
 */
final readonly class PracticeAnswerer
{
    /** The answers a scan gives, in order, then round again. */
    private const array SCANS = ['checkedIn', 'already', 'waiting', 'otherSession', 'canceled', 'notRegistered', 'unknown'];

    /** An hour, in seconds: the window of the numbers of links sent by email and of messages. */
    private const int HOUR = 3_600;

    /** The title of the other session a pass of another class names. */
    private const string OTHER_CLASS = 'Sample class';

    /**
     * @param  PracticeState  $states  What each person pressed.
     * @param  PracticeResources  $resources  The records as the API answers them.
     * @param  PracticeWriter  $writer  The check-in a refusal of a second check-in carries.
     * @param  PersonRepository  $people  The person who calls, whom the class names as its instructor.
     * @param  SessionDays  $days  Now, and the organization's days.
     * @param  MadeLimit  $made  Counts each walk-in code and message made, as the real operations do.
     * @param  SettingsReader  $settings  The numbers of links sent by email.
     * @param  RegistrationMessages  $messages  The numbers of messages in an hour.
     */
    public function __construct(
        private PracticeState $states,
        private PracticeResources $resources,
        private PracticeWriter $writer,
        private PersonRepository $people,
        private SessionDays $days,
        private MadeLimit $made,
        private SettingsReader $settings,
        private RegistrationMessages $messages,
    ) {}

    /**
     * The answer to an operation on the practice session.
     *
     * @param  string  $operationId  The operation.
     * @param  array<string, mixed>  $path  The path's values by parameter, the ids as they arrived.
     * @param  array<string, mixed>  $input  The input as its form request validated it, or the query of a list.
     * @param  Caller  $caller  Who is calling, given the practice session.
     * @return object|Refusal|null The resource, a 204's empty answer or a file; a refusal; null for an operation not answered on the practice session.
     */
    public function answer(string $operationId, array $path, array $input, Caller $caller): ?object
    {
        $instructor = $this->instructor($caller);
        if ($instructor === null) {
            return null;
        }
        $id = static fn (string $name): string => is_string($path[$name] ?? null) ? $path[$name] : '';
        if (! $this->onClass($path, $instructor)) {
            return null;
        }

        return match ($operationId) {
            'readSession' => $this->read($instructor, $input),
            'resetPracticeSession' => $this->reset($instructor, ($input['forTour'] ?? false) === true),
            'listSessionRegistrations' => $this->registrants($instructor, $input),
            'listSessionCheckIns' => $this->checkInList($instructor, $input),
            'listWalkInCodes' => $this->listed(WalkInCodeList::class, $this->resources->walkInCodes($this->states->read($instructor->publicId()), $instructor), $input),
            'listSessionSignatureRequests' => $this->listed(SignatureRequestList::class, $this->resources->signatureRequests($this->states->read($instructor->publicId()), $instructor), $input),
            'listSessionChangeRequests' => $this->listed(SessionChangeRequestList::class, $this->resources->changeRequests($this->states->read($instructor->publicId()), $instructor), $input),
            'listSessionTimeEntries' => $this->timeEntries($instructor, $input),
            'listSessionCheckInTablets' => new CheckInTabletList([]),
            'listRegistrationMessages' => $this->messages($instructor, $id('registrationId'), $input),
            'markRegistrationMessagesRead' => $this->readMark($instructor, $id('registrationId')),
            'listPersonReimbursementRequests' => $this->listed(ReimbursementRequestList::class, $this->resources->reimbursements($this->states->read($instructor->publicId()), $instructor), $input),
            'readProgram' => $this->resources->program($this->states->read($instructor->publicId())),
            'readRegistrationPhoto' => $this->photo($id('registrationId')),
            'checkInRegistration' => $this->checkIn($instructor, $caller, $input),
            'changeCheckIn' => $this->changeCheckIn($instructor, $id('checkInId'), $input),
            'removeCheckIn' => $this->removeCheckIn($instructor, $id('checkInId')),
            'markRegistrationNoShow' => $this->noShow($instructor, $caller, $id('registrationId'), true),
            'clearRegistrationNoShow' => $this->noShow($instructor, $caller, $id('registrationId'), false),
            'setRegistrationCompletion' => $this->completion($instructor, $id('registrationId'), $input),
            'clearRegistrationCompletion' => $this->completion($instructor, $id('registrationId'), null),
            'createSignatureRequest' => $this->signatureRequest($instructor, $id('checkInId'), $input),
            'createWalkInCode' => $this->walkInCode($instructor),
            'startTimeEntry' => $this->time($instructor, 'started'),
            'endTimeEntry' => $this->time($instructor, 'ended'),
            'submitSessionAttendance' => $this->submit($instructor),
            'requestSessionChange' => $this->requestChange($instructor, $input),
            'withdrawSessionChangeRequest' => $this->withdrawChange($instructor, $id('sessionChangeRequestId')),
            'sendSessionMessage' => $this->sessionMessage($instructor),
            'sendRegistrationMessage' => $this->reply($instructor, $id('registrationId'), $input),
            'setSessionLinks' => $this->links($instructor, $input),
            'changeProgramText' => $this->programText($instructor, $input),
            'setProgramPicture' => $this->resources->program($this->pressed($instructor, static fn (array $state): array => $state)),
            'createReimbursementRequest' => $this->reimburse($instructor, $input),
            'withdrawReimbursementRequest' => $this->withdrawReimbursement($instructor, $id('reimbursementRequestId')),
            default => null,
        };
    }

    /**
     * A record of the practice session as the caller would be given it now, for the version tag a write sends in
     * `If-Match`; null for a parameter that names none of its records.
     *
     * @param  string  $parameter  The path parameter the write takes the tag of.
     * @param  string  $id  Its value.
     * @param  Caller  $caller  Who is calling.
     */
    public function current(string $parameter, string $id, Caller $caller): ?object
    {
        $instructor = $this->instructor($caller);
        if ($instructor === null) {
            return null;
        }
        $state = $this->states->read($instructor->publicId());
        $registration = PracticeRoster::ofRegistration($id);
        $checkIn = PracticeRoster::ofCheckIn($id);
        $change = PracticeIds::numberOf(PracticeIds::CHANGE, $id);
        $reimbursement = PracticeIds::numberOf(PracticeIds::REIMBURSEMENT, $id);

        return match (true) {
            $parameter === 'sessionId' && $id === PracticeIds::EVENT => $this->resources->event($state, $instructor, $this->days->now()),
            $parameter === 'programId' && $id === PracticeIds::PROGRAM => $this->resources->program($state),
            $parameter === 'registrationId' && $registration !== null && in_array($registration, PracticeResources::onRoster($state), true) => $this->resources->registrant($state, $registration),
            $parameter === 'checkInId' && $checkIn !== null && PracticeResources::arrived($state, $checkIn) !== null => $this->resources->checkIn($state, $checkIn),
            $parameter === 'sessionChangeRequestId' && $change !== null && isset($state['changes'][$change]) => $this->resources->changeRequest($state, $instructor, $change),
            $parameter === 'reimbursementRequestId' && $reimbursement !== null && isset($state['reimbursements'][$reimbursement]) => $this->resources->reimbursement($state, $instructor, $reimbursement),
            default => null,
        };
    }

    /**
     * Start over: what was pressed forgotten, and the class put either in the state it starts in, or, for the
     * tour, in the one state in which every control the card's tour lights is on the card at once. The class
     * started minutes ago and Start session is not pressed; the next scan answers that the person is not
     * registered, with the walk-in's offer, which the card shows once it scans; Person with guests is here with
     * all their guests; Person yet to sign arrived and waits to sign; Sample Person is not here yet. A session
     * walk-in code is the card's own to make, since only the client that makes one is given its secret.
     * Answered as readSession answers the class.
     *
     * @param  Person  $instructor  Whose class.
     * @param  bool  $forTour  Whether it is set for the tour.
     */
    public function reset(Person $instructor, bool $forTour): object
    {
        $now = $this->days->now();
        $state = PracticeState::fresh($now);
        if ($forTour) {
            $at = $now->getTimestamp();
            $state['people'] = [
                PracticeRoster::GUESTS => ['arrived' => $at, 'in' => $at],
                PracticeRoster::NOT_SIGNED => ['arrived' => $at],
            ];
            $state['scans'] = array_search('notRegistered', self::SCANS, true);
        }
        $this->states->put($instructor->publicId(), $state);

        return $this->resources->event($state, $instructor, $now);
    }

    /**
     * The person who calls, as the class names its instructor; null for one not on record.
     *
     * @param  Caller  $caller  Who is calling.
     */
    private function instructor(Caller $caller): ?Person
    {
        $personId = $caller->signedInPersonId();

        return $personId === null ? null : $this->people->find($personId->value);
    }

    /**
     * Whether a path names the practice session alone: each id one of the class's own, the class, its
     * program, or a record of it whose type its parameter names, or the caller's own person. An id of another
     * shape that begins as theirs names nothing, and so does a record on file.
     *
     * @param  array<string, mixed>  $path  The path's values by parameter.
     * @param  Person  $instructor  Who is calling.
     */
    private function onClass(array $path, Person $instructor): bool
    {
        foreach ($path as $name => $value) {
            if (! is_string($value)) {
                return false;
            }
            if (! PracticeIds::is($value)) {
                if ($value !== $instructor->public_id) {
                    return false;
                }

                continue;
            }
            $known = match ($name) {
                'sessionId' => $value === PracticeIds::EVENT,
                'programId' => $value === PracticeIds::PROGRAM,
                'registrationId' => PracticeRoster::ofRegistration($value) !== null,
                'checkInId' => PracticeRoster::ofCheckIn($value) !== null,
                'sessionChangeRequestId' => PracticeIds::numberOf(PracticeIds::CHANGE, $value) !== null,
                'reimbursementRequestId' => PracticeIds::numberOf(PracticeIds::REIMBURSEMENT, $value) !== null,
                default => false,
            };
            if (! $known) {
                return false;
            }
        }

        return true;
    }

    /**
     * The roster.
     *
     * @param  Person  $instructor  Whose class.
     * @param  array<string, mixed>  $input  The query.
     */
    private function registrants(Person $instructor, array $input): RegistrantList
    {
        $items = $this->resources->registrants($this->states->read($instructor->publicId()));

        return new RegistrantList($items, null, null, ...self::total($items, $input));
    }

    /**
     * The class as readSession answers it, with each include the query names that a teaching card reads, every
     * one of which the instructor is given (API-25): the roster with each person's check-in, their time entry, the
     * walk-in codes and the signature requests, each the whole of its list, as one page holds the practice class's.
     * The includes of the session's admin page are none of the instructor's, so the practice class offers none.
     *
     * @param  Person  $instructor  Whose class.
     * @param  array<string, mixed>  $input  The query.
     */
    private function read(Person $instructor, array $input): SessionResource
    {
        $state = $this->states->read($instructor->publicId());
        $event = $this->resources->event($state, $instructor, $this->days->now());
        if (! is_string($input['include'] ?? null)) {
            return $event;
        }
        $named = explode(',', $input['include']);
        $total = ['returnTotalSize' => true];
        $values = [];
        $given = [SessionInclude::Registrations, SessionInclude::TimeEntries, SessionInclude::WalkInCodes, SessionInclude::SignatureRequests];
        foreach ($given as $include) {
            if (in_array($include->value, $named, true)) {
                $values[$include->value] = match ($include) {
                    SessionInclude::Registrations => $this->registrants($instructor, $total),
                    SessionInclude::TimeEntries => $this->timeEntries($instructor, $total),
                    SessionInclude::WalkInCodes => $this->listed(WalkInCodeList::class, $this->resources->walkInCodes($state, $instructor), $total),
                    SessionInclude::SignatureRequests => $this->listed(SignatureRequestList::class, $this->resources->signatureRequests($state, $instructor), $total),
                };
            }
        }

        return $event->withIncluded(new Included($values, $given, []));
    }

    /**
     * The check-ins at the class.
     *
     * @param  Person  $instructor  Whose class.
     * @param  array<string, mixed>  $input  The query.
     */
    private function checkInList(Person $instructor, array $input): CheckInList
    {
        $items = $this->resources->checkIns($this->states->read($instructor->publicId()));

        return new CheckInList($items, null, null, ...self::total($items, $input));
    }

    /**
     * The instructor's time entry.
     *
     * @param  Person  $instructor  Whose class.
     * @param  array<string, mixed>  $input  The query.
     */
    private function timeEntries(Person $instructor, array $input): TimeEntryList
    {
        $items = [$this->resources->timeEntry($this->states->read($instructor->publicId()), $instructor)];

        return new TimeEntryList($items, null, null, ...self::total($items, $input));
    }

    /**
     * The messages about one person's registration.
     *
     * @param  Person  $instructor  Whose class.
     * @param  string  $registrationId  The registration.
     * @param  array<string, mixed>  $input  The query.
     * @return ?Page<RegistrationMessage>
     */
    private function messages(Person $instructor, string $registrationId, array $input): ?Page
    {
        $state = $this->states->read($instructor->publicId());
        $key = $this->onRoster($state, $registrationId);
        if ($key === null) {
            return null;
        }
        $items = $this->resources->messages($state, $key, $instructor);

        return new Page($items, null, null, ...self::total($items, $input));
    }

    /**
     * Mark a person's thread read by the instructor, up to now (EVT-46); null for a registration not on the roster.
     * Reading is no press of the card, so the class does not move on.
     *
     * @param  Person  $instructor  Whose class.
     * @param  string  $registrationId  The registration.
     */
    private function readMark(Person $instructor, string $registrationId): ?Response
    {
        $marked = false;
        $this->states->change($instructor->publicId(), function (array $state) use ($registrationId, &$marked): array {
            $key = $this->onRoster($state, $registrationId);
            if ($key === null) {
                return $state;
            }
            $marks = is_array($state['readMarks'] ?? null) ? $state['readMarks'] : [];
            $marks[$key] = $this->days->now()->getTimestamp();
            $state['readMarks'] = $marks;
            $marked = true;

            return $state;
        });

        return $marked ? new Response('', 204) : null;
    }

    /**
     * A page of a list held whole: every row, with the count where it was asked for.
     *
     * @template T of object
     *
     * @param  class-string<T>  $class  The list's resource class.
     * @param  list<object>  $items  Its rows.
     * @param  array<string, mixed>  $input  The query.
     * @return T
     */
    private function listed(string $class, array $items, array $input): object
    {
        return new $class($items, null, null, ...self::total($items, $input));
    }

    /**
     * The count a list gives where it was asked for, and whether it stopped at its ceiling: neither where it
     * was not.
     *
     * @param  list<object>  $items  The rows.
     * @param  array<string, mixed>  $input  The query.
     * @return array{0: ?int, 1: ?bool}
     */
    private static function total(array $items, array $input): array
    {
        $asked = filter_var($input['returnTotalSize'] ?? false, FILTER_VALIDATE_BOOLEAN);

        return $asked ? [count($items), false] : [null, null];
    }

    /**
     * The roster photo of Person with a photo, a drawing; not found for anyone else, who has none.
     *
     * @param  string  $registrationId  The registration.
     */
    private function photo(string $registrationId): StoredFileDownload|Refusal
    {
        if (PracticeRoster::ofRegistration($registrationId) !== PracticeRoster::PHOTO) {
            return StandardRefusals::notFound();
        }
        $path = PracticeResources::photoPath();
        $bytes = (string) file_get_contents($path);

        return new StoredFileDownload(new OpenedFile(PracticeIds::numbered(PracticeIds::PHOTO, 1), StoredFileType::Png, strlen($bytes), hash('sha256', $bytes), new \SplFileObject($path, 'rb'), null), 'rosterPhoto.png');
    }

    /**
     * Check a person in by name, or answer a scan.
     *
     * @param  Person  $instructor  Whose class.
     * @param  Caller  $caller  Who is calling, to whom a refusal's check-in is written.
     * @param  array<string, mixed>  $input  The registration or the code scanned, and whether they came late.
     */
    private function checkIn(Person $instructor, Caller $caller, array $input): object
    {
        $scanned = isset($input['credential']);
        $registrationId = is_string($input['registrationId'] ?? null) ? $input['registrationId'] : '';
        $key = null;
        $refusal = null;
        $state = $this->pressed($instructor, function (array $state) use ($scanned, $registrationId, $input, &$key, &$refusal): array {
            if (PracticeResources::moment($state['submitted'] ?? null) !== null) {
                $refusal = CheckIns::submitted();

                return $state;
            }
            if ($scanned) {
                $which = self::SCANS[(int) ($state['scans'] ?? 0) % count(self::SCANS)];
                $state['scans'] = (int) ($state['scans'] ?? 0) + 1;
                [$state, $key, $refusal] = $this->scan($state, $which);

                return $state;
            }
            $key = $this->onRoster($state, $registrationId);
            if ($key === null) {
                $refusal = SessionRepository::unknown('registrationId', 'It names no registration on record.');

                return $state;
            }
            [$state, $refusal] = $this->arrive($state, $key, ($input['late'] ?? false) === true, null);

            return $state;
        });

        return $this->checkInOutcome($state, $caller, $key, $refusal);
    }

    /**
     * One answer of a scan, and the state it leaves.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     * @param  string  $which  Which answer.
     * @return array{0: array<string, mixed>, 1: ?string, 2: ?Refusal} The state, the person the scan named, and the refusal; no person for a code that names nobody on the roster.
     */
    private function scan(array $state, string $which): array
    {
        $person = match ($which) {
            'checkedIn', 'already' => PracticeRoster::SAMPLE,
            'waiting' => PracticeRoster::NOT_SIGNED,
            default => null,
        };
        if ($person !== null) {
            [$state, $refusal] = $this->arrive($state, $person, false, AccessCredentialType::Badge->value);

            return [$state, $person, $refusal];
        }

        return [$state, null, match ($which) {
            'otherSession' => CheckInScans::otherClassRefusal(self::OTHER_CLASS, $this->days->local($this->days->now())->modify('+1 day')),
            'canceled' => CheckIns::notValid(CheckIns::CANCELED),
            'notRegistered' => CheckInScans::notRegisteredRefusal(true),
            default => CheckInScans::notAccepted(CredentialNotAcceptedReason::CredentialUnknown),
        }];
    }

    /**
     * A person arrives at the class: checked in now where they have nothing left to sign, and otherwise
     * marked as arrived and waiting to sign; a no-show mark is cleared. A person here already, or waiting with
     * something still to sign, is refused `alreadyCheckedIn`; one who waits and has signed since is checked in.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     * @param  string  $key  The person.
     * @param  bool  $late  Whether they came late.
     * @param  ?string  $credential  The type of code scanned; null for a tap on their name.
     * @return array{0: array<string, mixed>, 1: ?Refusal} The state, and the refusal; none where they arrived.
     */
    private function arrive(array $state, string $key, bool $late, ?string $credential): array
    {
        $marks = PracticeResources::marks($state, $key);
        $now = $this->days->now()->getTimestamp();
        $signed = PracticeResources::stillToSign($state, $key) === [];
        if (PracticeResources::in($state, $key) !== null || (PracticeResources::arrived($state, $key) !== null && ! $signed)) {
            return [$state, $this->already($state, $key)];
        }
        $marks['arrived'] ??= $now;
        if ($signed) {
            $marks['in'] = $now;
        }
        $marks['late'] = $late;
        $marks['noShow'] = false;
        $marks['credential'] = $credential;
        $state['people'][$key] = $marks;

        return [$state, null];
    }

    /**
     * The refusal of a second check-in of a person, which names the time they were checked in, or that they wait
     * to sign.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     * @param  string  $key  The person.
     */
    private function already(array $state, string $key): Refusal
    {
        $in = PracticeResources::in($state, $key);

        return CheckIns::already($in === null ? null : $this->days->local($in));
    }

    /**
     * The answer to a check-in, or a mark that a check-in refuses: the person's check-in, or the refusal, which
     * for a person checked in already carries the check-in that stands, as the real operation's does.
     *
     * @param  array<string, mixed>  $state  What was pressed, after.
     * @param  Caller  $caller  Who is calling.
     * @param  ?string  $key  The person named; null for none.
     * @param  ?Refusal  $refusal  The refusal; null where the person arrived.
     */
    private function checkInOutcome(array $state, Caller $caller, ?string $key, ?Refusal $refusal): object
    {
        if ($refusal === null) {
            return $key === null ? throw new \LogicException('A check-in of the practice session names its person.') : $this->resources->checkIn($state, $key);
        }
        if ($refusal->code !== RefusalCode::AlreadyCheckedIn || $key === null) {
            return $refusal;
        }

        return new Refusal($refusal->code, $refusal->message, $refusal->devMessage, checkIn: $this->writer->fields($this->resources->checkIn($state, $key), $caller));
    }

    /**
     * Late, left early, or how many guests came, on a person who arrived.
     *
     * @param  Person  $instructor  Whose class.
     * @param  string  $checkInId  The check-in.
     * @param  array<string, mixed>  $input  The fields sent.
     */
    private function changeCheckIn(Person $instructor, string $checkInId, array $input): ?object
    {
        $key = PracticeRoster::ofCheckIn($checkInId);
        $outcome = null;
        $state = $this->pressed($instructor, function (array $state) use ($key, $input, &$outcome): array {
            if ($key === null || PracticeResources::arrived($state, $key) === null) {
                return $state;
            }
            if (PracticeResources::moment($state['submitted'] ?? null) !== null) {
                $outcome = CheckIns::submitted();

                return $state;
            }
            $marks = PracticeResources::marks($state, $key);
            foreach (['late', 'leftEarly'] as $field) {
                if (is_bool($input[$field] ?? null)) {
                    $marks[$field] = $input[$field];
                }
            }
            if (is_int($input['guestsPresent'] ?? null)) {
                $marks['guestsPresent'] = min($input['guestsPresent'], PracticeRoster::guests($key));
            }
            $state['people'][$key] = $marks;
            $outcome = $key;

            return $state;
        });

        return is_string($outcome) ? $this->resources->checkIn($state, $outcome) : $outcome;
    }

    /**
     * Undo a check-in, or an arrival that waits to sign.
     *
     * @param  Person  $instructor  Whose class.
     * @param  string  $checkInId  The check-in.
     */
    private function removeCheckIn(Person $instructor, string $checkInId): ?object
    {
        $key = PracticeRoster::ofCheckIn($checkInId);
        $outcome = null;
        $this->pressed($instructor, function (array $state) use ($key, &$outcome): array {
            if ($key === null || PracticeResources::arrived($state, $key) === null) {
                return $state;
            }
            if (PracticeResources::moment($state['submitted'] ?? null) !== null) {
                $outcome = CheckIns::submitted();

                return $state;
            }
            $marks = PracticeResources::marks($state, $key);
            unset($marks['arrived'], $marks['in'], $marks['late'], $marks['leftEarly'], $marks['guestsPresent'], $marks['credential'], $marks['completed']);
            $state['people'][$key] = $marks;
            $outcome = new Response('', 204);

            return $state;
        });

        return $outcome;
    }

    /**
     * Mark a person a no-show at the class, or clear the mark. A person checked in is not marked.
     *
     * @param  Person  $instructor  Whose class.
     * @param  Caller  $caller  Who is calling, to whom a refusal's check-in is written.
     * @param  string  $registrationId  The registration.
     * @param  bool  $set  Whether to set it.
     */
    private function noShow(Person $instructor, Caller $caller, string $registrationId, bool $set): ?object
    {
        $key = null;
        $refusal = null;
        $state = $this->pressed($instructor, function (array $state) use ($registrationId, $set, &$key, &$refusal): array {
            $key = $this->onRoster($state, $registrationId);
            if ($key === null) {
                return $state;
            }
            if (PracticeResources::moment($state['submitted'] ?? null) !== null) {
                $refusal = CheckIns::submitted();

                return $state;
            }
            if ($set && PracticeResources::arrived($state, $key) !== null) {
                $refusal = $this->already($state, $key);

                return $state;
            }
            $state['people'][$key] = [...PracticeResources::marks($state, $key), 'noShow' => $set];

            return $state;
        });
        if ($refusal !== null) {
            return $this->checkInOutcome($state, $caller, $key, $refusal);
        }

        return $key === null ? null : $this->resources->registrant($state, $key);
    }

    /**
     * Mark a person completed, or as having not completed with a note, or clear either mark: only a person
     * checked in.
     *
     * @param  Person  $instructor  Whose class.
     * @param  string  $registrationId  The registration.
     * @param  ?array<string, mixed>  $input  The mark sent; null to clear it.
     */
    private function completion(Person $instructor, string $registrationId, ?array $input): ?object
    {
        $outcome = null;
        $state = $this->pressed($instructor, function (array $state) use ($registrationId, $input, &$outcome): array {
            $key = $this->onRoster($state, $registrationId);
            if ($key === null) {
                return $state;
            }
            if (PracticeResources::moment($state['submitted'] ?? null) !== null) {
                $outcome = CheckIns::submitted();

                return $state;
            }
            if (PracticeResources::in($state, $key) === null) {
                $outcome = Completions::notCheckedIn();

                return $state;
            }
            $marks = PracticeResources::marks($state, $key);
            unset($marks['completed'], $marks['notCompleted'], $marks['note']);
            $status = CompletionStatus::tryFrom((string) ($input['status'] ?? ''));
            if ($status === CompletionStatus::Completed) {
                $marks['completed'] = $this->days->now()->getTimestamp();
            }
            if ($status === CompletionStatus::Incomplete) {
                $marks['notCompleted'] = $this->days->now()->getTimestamp();
                $marks['note'] = is_string($input['note'] ?? null) ? $input['note'] : null;
            }
            $state['people'][$key] = $marks;
            $outcome = $key;

            return $state;
        });

        return is_string($outcome) ? $this->resources->registrant($state, $outcome) : $outcome;
    }

    /**
     * Show code to sign, or Email the link, for a person who waits to sign: the request is made, and its person
     * signs at the next press.
     *
     * @param  Person  $instructor  Whose class.
     * @param  string  $checkInId  The check-in that waits.
     * @param  array<string, mixed>  $input  How it is sent, and the document.
     */
    private function signatureRequest(Person $instructor, string $checkInId, array $input): ?object
    {
        $key = PracticeRoster::ofCheckIn($checkInId);
        $outcome = null;
        $state = $this->pressed($instructor, function (array $state) use ($key, $input, &$outcome): array {
            if ($key === null || PracticeResources::arrived($state, $key) === null) {
                return $state;
            }
            if (PracticeResources::moment($state['submitted'] ?? null) !== null) {
                $outcome = SignatureRequests::submittedRefusal();

                return $state;
            }
            if (! PracticeResources::waits($state, $key) || PracticeResources::stillToSign($state, $key) === []) {
                $outcome = SignatureRequests::notWaiting(PracticeRoster::name($key));

                return $state;
            }
            if (isset($input['documentId']) && $input['documentId'] !== PracticeIds::DOCUMENT) {
                $outcome = SignatureRequests::nothingLeftThere(PracticeRoster::name($key));

                return $state;
            }
            $email = ($input['delivery'] ?? null) === SignatureRequestDelivery::Email->value;
            if ($email) {
                $over = $this->emailsOver($state, $key);
                if ($over !== null) {
                    $outcome = $over;

                    return $state;
                }
                $state = $this->emailed($state, $key);
            }
            $requests = is_array($state['requests'] ?? null) ? $state['requests'] : [];
            $number = $requests === [] ? 1 : max(array_keys($requests)) + 1;
            $requests[$number] = [
                'person' => $key,
                'delivery' => $email ? SignatureRequestDelivery::Email->value : SignatureRequestDelivery::Code->value,
                'typed' => is_string($input['email'] ?? null),
                'at' => $this->days->now()->getTimestamp(),
                'signedAt' => null,
            ];
            $state['requests'] = $requests;
            $outcome = $number;

            return $state;
        }, keepsSigning: true);

        return is_int($outcome) ? $this->resources->signatureRequest($state, $instructor, $outcome, withSecret: true) : $outcome;
    }

    /**
     * Whom a link sent by email for a person goes to, as the real press counts them: the person, or the address
     * typed in their place, and for the person under 18 a parent or guardian on record as well.
     *
     * @param  string  $key  The person.
     */
    private static function emailTargets(string $key): int
    {
        return $key === PracticeRoster::MINOR ? 2 : 1;
    }

    /**
     * The refusal of a link sent by email past the person's number for their check-in, or past the class's number
     * in the hour, by the same settings and in the same words as a real class; null within both.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     * @param  string  $key  The person.
     */
    private function emailsOver(array $state, string $key): Refusal|RefusalResponse|null
    {
        $perPerson = max(1, $this->settings->integer(RegistrationSettings::SIGNATURE_REQUEST_EMAILS_PER_PERSON));
        $sent = (int) (PracticeResources::marks($state, $key)['emailed'] ?? 0);
        if ($sent + 1 > $perPerson) {
            return SignatureRequestEmails::personOverRefusal(PracticeRoster::name($key));
        }
        $now = $this->days->now();
        $inTheHour = [];
        foreach (is_array($state['emails'] ?? null) ? $state['emails'] : [] as [$at, $targets]) {
            if ($at > $now->getTimestamp() - self::HOUR) {
                array_push($inTheHour, ...array_fill(0, (int) $targets, (int) $at));
            }
        }
        sort($inTheHour);
        $perSession = max(1, $this->settings->integer(RegistrationSettings::SIGNATURE_REQUEST_EMAILS_PER_EVENT_PER_HOUR));
        $targets = self::emailTargets($key);
        if (count($inTheHour) + $targets <= $perSession) {
            return null;
        }
        // Room is made as the oldest of the hour's links age out of it, as on a real class.
        $freed = count($inTheHour) + $targets - $perSession;
        $oldest = $inTheHour[min($freed, count($inTheHour)) - 1] ?? null;
        $until = new \DateTimeImmutable('@'.(($oldest ?? $now->getTimestamp()) + self::HOUR));

        return SignatureRequestEmails::classOverRefusal($this->days->local($until), max(1, $until->getTimestamp() - $now->getTimestamp()));
    }

    /**
     * The state once a link was sent by email for a person: counted for their check-in and for the class's hour.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     * @param  string  $key  The person.
     * @return array<string, mixed>
     */
    private function emailed(array $state, string $key): array
    {
        $marks = PracticeResources::marks($state, $key);
        $marks['emailed'] = (int) ($marks['emailed'] ?? 0) + 1;
        $state['people'][$key] = $marks;
        $emails = is_array($state['emails'] ?? null) ? $state['emails'] : [];
        $emails[] = [$this->days->now()->getTimestamp(), self::emailTargets($key)];
        $state['emails'] = $emails;

        return $state;
    }

    /**
     * Add a walk-in, or New code: a walk-in code open, which is paid for at the next press.
     *
     * @param  Person  $instructor  Whose class.
     */
    private function walkInCode(Person $instructor): object
    {
        $number = 0;
        $state = $this->pressed($instructor, function (array $state) use (&$number): array {
            $number = (int) ($state['walkInNumber'] ?? 0) + 1;
            $state['walkInNumber'] = $number;
            $state['walkIn'] = 'open';
            $state['walkInAt'] = [...(is_array($state['walkInAt'] ?? null) ? $state['walkInAt'] : []), $number => $this->days->now()->getTimestamp()];

            return $state;
        }, keepsWalkIn: true);
        // Counted against the instructor's codes made, as a real code is, once made (EVT-40).
        $this->made->countMade(RateLimitClass::WalkInCode, $instructor->publicId());

        return $this->resources->walkInCode($state, $instructor, $number, listed: false);
    }

    /**
     * Start session or End session: the moment kept the first time it is pressed, and the time entry answered.
     *
     * @param  Person  $instructor  Whose class.
     * @param  string  $which  `started` or `ended`.
     */
    private function time(Person $instructor, string $which): object
    {
        $now = $this->days->now()->getTimestamp();
        $state = $this->pressed($instructor, static function (array $state) use ($which, $now): array {
            $state[$which] ??= $now;
            if ($which === 'ended') {
                $state['started'] ??= $now;
            }

            return $state;
        });

        return $this->resources->timeEntry($state, $instructor);
    }

    /**
     * Submit attendance: the class is drawn as submitted, which ends it, and its codes run out.
     *
     * @param  Person  $instructor  Whose class.
     */
    private function submit(Person $instructor): object
    {
        $now = $this->days->now()->getTimestamp();
        $state = $this->pressed($instructor, static function (array $state) use ($now): array {
            $state['submitted'] ??= $now;
            $state['ended'] ??= $now;
            $state['walkIn'] = $state['walkIn'] === null ? null : 'ended';

            return $state;
        });

        return $this->resources->event($state, $instructor, $this->days->now());
    }

    /**
     * Ask to move or Ask to cancel: the request waits, refused while one waits already.
     *
     * @param  Person  $instructor  Whose class.
     * @param  array<string, mixed>  $input  What is asked, and why.
     */
    private function requestChange(Person $instructor, array $input): object
    {
        $outcome = null;
        $state = $this->pressed($instructor, function (array $state) use ($input, &$outcome): array {
            $pending = PracticeResources::pendingChange($state);
            if ($pending !== null) {
                $outcome = SessionChangeRequests::pendingRefusal($pending['id'], $pending['type']);

                return $state;
            }
            $changes = is_array($state['changes'] ?? null) ? $state['changes'] : [];
            $number = $changes === [] ? 1 : max(array_keys($changes)) + 1;
            $type = SessionChangeRequestType::tryFrom((string) ($input['type'] ?? '')) ?? SessionChangeRequestType::Cancel;
            $changes[$number] = [
                'type' => $type->value,
                'reason' => is_string($input['reason'] ?? null) ? $input['reason'] : null,
                'startsAt' => $type === SessionChangeRequestType::Move && is_string($input['startsAt'] ?? null) ? $input['startsAt'] : null,
                'endsAt' => $type === SessionChangeRequestType::Move && is_string($input['endsAt'] ?? null) ? $input['endsAt'] : null,
                'state' => SessionChangeRequestState::Pending->value,
                'at' => $this->days->now()->getTimestamp(),
            ];
            $state['changes'] = $changes;
            $outcome = $number;

            return $state;
        });

        return is_int($outcome) ? $this->resources->changeRequest($state, $instructor, $outcome) : ($outcome ?? throw new \LogicException('A change request answers a request or a refusal.'));
    }

    /**
     * Withdraw the change request that waits.
     *
     * @param  Person  $instructor  Whose class.
     * @param  string  $changeId  The request.
     */
    private function withdrawChange(Person $instructor, string $changeId): ?object
    {
        $number = PracticeIds::numberOf(PracticeIds::CHANGE, $changeId);
        $found = false;
        $now = $this->days->now()->getTimestamp();
        $state = $this->pressed($instructor, static function (array $state) use ($number, $now, &$found): array {
            if ($number === null || ! isset($state['changes'][$number])) {
                return $state;
            }
            $found = true;
            if ($state['changes'][$number]['state'] === SessionChangeRequestState::Pending->value) {
                $state['changes'][$number]['state'] = SessionChangeRequestState::Withdrawn->value;
                $state['changes'][$number]['decided'] = $now;
            }

            return $state;
        });

        return $found && $number !== null ? $this->resources->changeRequest($state, $instructor, $number) : null;
    }

    /**
     * Message the class: how many people it would tell, the people on the roster, and nothing sent.
     *
     * @param  Person  $instructor  Whose class.
     */
    private function sessionMessage(Person $instructor): SessionMessageSent
    {
        $state = $this->pressed($instructor, static fn (array $state): array => $state);

        return new SessionMessageSent(count(PracticeResources::onRoster($state)));
    }

    /**
     * A reply to a person about their registration, which sends nothing.
     *
     * @param  Person  $instructor  Whose class.
     * @param  string  $registrationId  The registration.
     * @param  array<string, mixed>  $input  What it says.
     */
    private function reply(Person $instructor, string $registrationId, array $input): ?object
    {
        $number = null;
        $over = null;
        $state = $this->pressed($instructor, function (array $state) use ($registrationId, $input, &$number, &$over): array {
            $key = $this->onRoster($state, $registrationId);
            if ($key === null) {
                return $state;
            }
            $over = $this->messagesOver($state);
            if ($over !== null) {
                return $state;
            }
            $messages = is_array($state['messages'] ?? null) ? $state['messages'] : [];
            $number = max([1, ...array_keys($messages)]) + 1;
            $messages[$number] = ['person' => $key, 'text' => (string) ($input['text'] ?? ''), 'at' => $this->days->now()->getTimestamp()];
            $state['messages'] = $messages;

            return $state;
        });
        if ($over !== null) {
            return $over;
        }
        if ($number === null) {
            return null;
        }
        // Counted against the instructor's messages written, as a real one is, once written (EVT-46).
        $this->made->countMade(RateLimitClass::RegistrationMessage, $instructor->publicId());
        foreach ($this->resources->messages($state, (string) $state['messages'][$number]['person'], $instructor) as $message) {
            if ($message->id->value === PracticeIds::numbered(PracticeIds::MESSAGE, $number)) {
                return $message;
            }
        }

        throw new \LogicException('A reply sent is among the messages of its registration.');
    }

    /**
     * The refusal of a reply past the writer's number in the hour or the class's, by the same settings and in the
     * same words as a real class; null within both. Every reply on the practice session is the instructor's own.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     */
    private function messagesOver(array $state): ?RefusalResponse
    {
        $now = $this->days->now();
        $written = [];
        foreach (is_array($state['messages'] ?? null) ? $state['messages'] : [] as $message) {
            if (is_int($message['at'] ?? null) && $message['at'] > $now->getTimestamp() - self::HOUR) {
                $written[] = new \DateTimeImmutable('@'.$message['at']);
            }
        }
        usort($written, static fn (\DateTimeImmutable $one, \DateTimeImmutable $other): int => $one <=> $other);
        $local = fn (\DateTimeInterface $moment): \DateTimeImmutable => $this->days->local($moment);

        return RegistrationMessages::pastTheHour($written, $this->messages->mostByWriter(), false, $now, $local)
            ?? RegistrationMessages::pastTheHour($written, $this->messages->mostByClass(), true, $now, $local);
    }

    /**
     * Links: the class's own links set whole.
     *
     * @param  Person  $instructor  Whose class.
     * @param  array<string, mixed>  $input  The links.
     */
    private function links(Person $instructor, array $input): object
    {
        $links = array_values(array_map(static fn (array $link): array => ['title' => (string) $link['title'], 'description' => trim((string) ($link['description'] ?? '')), 'url' => (string) $link['url']], is_array($input['links'] ?? null) ? $input['links'] : []));
        $state = $this->pressed($instructor, static function (array $state) use ($links): array {
            $state['links'] = $links;

            return $state;
        });

        return $this->resources->event($state, $instructor, $this->days->now());
    }

    /**
     * Edit the program: its description for the day.
     *
     * @param  Person  $instructor  Whose class.
     * @param  array<string, mixed>  $input  The description.
     */
    private function programText(Person $instructor, array $input): object
    {
        $now = $this->days->now()->getTimestamp();
        $state = $this->pressed($instructor, static function (array $state) use ($input, $now): array {
            $state['program'] = ['description' => (string) ($input['description'] ?? ''), 'at' => $now];

            return $state;
        });

        return $this->resources->program($state);
    }

    /**
     * Ask for a reimbursement on the class: the request waits, and nothing is kept of its receipt but its size.
     *
     * @param  Person  $instructor  Whose class.
     * @param  array<string, mixed>  $input  The amount, what it was for, how it is paid and the receipt's pictures.
     */
    private function reimburse(Person $instructor, array $input): object
    {
        $receipts = [];
        foreach (is_array($input['receiptsBase64'] ?? null) ? $input['receiptsBase64'] : [] as $picture) {
            $size = @getimagesizefromstring((string) base64_decode((string) $picture, true));
            $receipts[] = is_array($size) ? [(int) $size[0], (int) $size[1]] : [0, 0];
        }
        $number = 0;
        $state = $this->pressed($instructor, function (array $state) use ($input, $receipts, &$number): array {
            $asked = is_array($state['reimbursements'] ?? null) ? $state['reimbursements'] : [];
            $number = $asked === [] ? 1 : max(array_keys($asked)) + 1;
            $amount = is_array($input['amount'] ?? null) ? $input['amount'] : [];
            $asked[$number] = [
                'amount' => (int) ($amount['amount'] ?? 0),
                'currency' => (string) ($amount['currency'] ?? ''),
                'description' => (string) ($input['description'] ?? ''),
                'method' => (string) ($input['method'] ?? ''),
                'receipts' => $receipts,
                'at' => $this->days->now()->getTimestamp(),
            ];
            $state['reimbursements'] = $asked;

            return $state;
        });

        return $this->resources->reimbursement($state, $instructor, $number);
    }

    /**
     * Withdraw a reimbursement request that waits.
     *
     * @param  Person  $instructor  Whose class.
     * @param  string  $requestId  The request.
     */
    private function withdrawReimbursement(Person $instructor, string $requestId): ?object
    {
        $number = PracticeIds::numberOf(PracticeIds::REIMBURSEMENT, $requestId);
        $found = false;
        $now = $this->days->now()->getTimestamp();
        $state = $this->pressed($instructor, static function (array $state) use ($number, $now, &$found): array {
            if ($number === null || ! isset($state['reimbursements'][$number])) {
                return $state;
            }
            $found = true;
            $state['reimbursements'][$number]['withdrawn'] ??= $now;

            return $state;
        });

        return $found && $number !== null ? $this->resources->reimbursement($state, $instructor, $number) : null;
    }

    /**
     * The person a registration of the roster is for; null for one not on it.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     * @param  string  $registrationId  The registration.
     */
    private function onRoster(array $state, string $registrationId): ?string
    {
        $key = PracticeRoster::ofRegistration($registrationId);

        return $key !== null && in_array($key, PracticeResources::onRoster($state), true) ? $key : null;
    }

    /**
     * Make a press, under the lock on the person: first the class moves on as nobody scanning a practice code
     * would, then the press itself.
     *
     * @param  Person  $instructor  Whose class.
     * @param  \Closure(array<string, mixed>): array<string, mixed>  $press  The press.
     * @param  bool  $keepsWalkIn  Whether the press is the walk-in's own, which leaves its code as it is.
     * @param  bool  $keepsSigning  Whether the press is a code to sign's own, which leaves the codes to sign as they are.
     * @return array<string, mixed> The state after.
     */
    private function pressed(Person $instructor, \Closure $press, bool $keepsWalkIn = false, bool $keepsSigning = false): array
    {
        return $this->states->change($instructor->publicId(), function (array $state) use ($press, $keepsWalkIn, $keepsSigning): array {
            if (! $keepsWalkIn) {
                $state = self::walkInMoves($state);
            }
            if (! $keepsSigning) {
                $state = $this->signs($state);
            }

            return $press($state);
        });
    }

    /**
     * The walk-in code moved one step, as at each other press: open, it is paid for, or runs out where
     * Walk-in Person joined already; paid for, Walk-in Person is on the roster.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     * @return array<string, mixed>
     */
    private static function walkInMoves(array $state): array
    {
        $state['walkIn'] = match ($state['walkIn'] ?? null) {
            'open' => ($state['joined'] ?? false) === true ? 'ended' : 'paying',
            'paying' => 'used',
            default => $state['walkIn'] ?? null,
        };
        if ($state['walkIn'] === 'used') {
            $state['joined'] = true;
        }

        return $state;
    }

    /**
     * Every code to sign, and every link sent, that is open signed, as at each other press: its person has
     * nothing left to sign, and where they wait, they are checked in.
     *
     * @param  array<string, mixed>  $state  What was pressed.
     * @return array<string, mixed>
     */
    private function signs(array $state): array
    {
        $now = $this->days->now()->getTimestamp();
        foreach (is_array($state['requests'] ?? null) ? $state['requests'] : [] as $number => $request) {
            $key = (string) $request['person'];
            $newest = max([0, ...array_keys(array_filter($state['requests'], static fn (array $one): bool => $one['person'] === $key))]) === $number;
            if ($request['signedAt'] !== null || ! $newest || ! PracticeResources::waits($state, $key)) {
                continue;
            }
            $state['requests'][$number]['signedAt'] = $now;
            $marks = PracticeResources::marks($state, $key);
            $marks['signed'] = true;
            $marks['in'] = $now;
            $state['people'][$key] = $marks;
        }

        return $state;
    }
}
