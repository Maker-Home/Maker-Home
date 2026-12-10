<?php

declare(strict_types=1);

namespace App\Services\Events\Practice;

use App\Contracts\People\PersonRecords;
use App\Contracts\RateLimits\MadeLimit;
use App\Contracts\SettingsReader;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\EventChangeRequests\EventChangeRequestState;
use App\Enums\EventChangeRequests\EventChangeRequestType;
use App\Enums\EventGround\CompletionStatus;
use App\Enums\Files\StoredFileType;
use App\Enums\Registrations\CredentialNotAcceptedReason;
use App\Enums\Registrations\SignatureRequestDelivery;
use App\Http\Resources\EventChangeRequests\EventChangeRequestList;
use App\Http\Resources\Hardware\CheckInTabletList;
use App\Http\Resources\Registrations\EventCheckInList;
use App\Http\Resources\Registrations\EventWalkInCodeList;
use App\Http\Resources\Registrations\RegistrantList;
use App\Http\Resources\Registrations\RegistrationMessage;
use App\Http\Resources\Registrations\SignatureRequestList;
use App\Http\Resources\Reimbursements\ReimbursementRequestList;
use App\Http\Resources\TimeEntries\TimeEntryList;
use App\Models\People\Person;
use App\Services\EventChangeRequests\EventChangeRequests;
use App\Services\Events\EventBook;
use App\Services\Events\EventDays;
use App\Services\Registrations\CheckIns;
use App\Services\Registrations\CheckInScans;
use App\Services\Registrations\Completions;
use App\Services\Registrations\RegistrationMessages;
use App\Services\Registrations\SignatureRequestEmails;
use App\Services\Registrations\SignatureRequests;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\Events\PracticeIds;
use App\Support\Files\OpenedFile;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationSettings;
use Illuminate\Http\Response;

/**
 * The one place the practice class is answered (docs/design.md EVT-48): each operation the teacher card makes
 * on a class, by its id, with the same inputs as on a real class, the input checked by the operation's own form
 * request first. A read answers what was pressed ({@see PracticeState}) in the real resource classes
 * ({@see PracticeAnswers}); a write changes what was pressed, under the lock on the person, and answers as the
 * real operation does, with the real refusal for the same state, in the real words. A write runs no service of
 * the system, touches no record, charges nothing, grants nothing, sends nothing and announces nothing. An
 * operation the card does not make on a class is answered null, which the step that answers the practice class
 * answers as an id that names nothing.
 *
 * Each press but a code's own moves the class on as nobody scanning a practice code would: an event walk-in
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
    private const array SCANS = ['checkedIn', 'already', 'waiting', 'otherClass', 'canceled', 'notRegistered', 'unknown'];

    /** An hour, in seconds: the window of the numbers of links sent by email and of messages. */
    private const int HOUR = 3_600;

    /** The title of the other class a pass of another class names. */
    private const string OTHER_CLASS = 'Sample class';

    /**
     * @param  PracticeState  $states  What each person pressed.
     * @param  PracticeAnswers  $answers  The records as the API answers them.
     * @param  PracticeWriter  $writer  The check-in a refusal of a second check-in carries.
     * @param  PersonRecords  $people  The person who calls, whom the class names as its instructor.
     * @param  EventDays  $days  Now, and the organization's days.
     * @param  MadeLimit  $made  Counts each walk-in code and message made, as the real operations do.
     * @param  SettingsReader  $settings  The numbers of links sent by email.
     * @param  RegistrationMessages  $messages  The numbers of messages in an hour.
     */
    public function __construct(
        private PracticeState $states,
        private PracticeAnswers $answers,
        private PracticeWriter $writer,
        private PersonRecords $people,
        private EventDays $days,
        private MadeLimit $made,
        private SettingsReader $settings,
        private RegistrationMessages $messages,
    ) {}

    /**
     * The answer to an operation on the practice class.
     *
     * @param  string  $operationId  The operation.
     * @param  array<string, mixed>  $path  The path's values by parameter, the ids as they arrived.
     * @param  array<string, mixed>  $input  The input as its form request validated it, or the query of a list.
     * @param  Caller  $caller  Who is calling, given the practice class.
     * @return object|Refusal|null The resource, a 204's empty answer or a file; a refusal; null for an operation not answered on the practice class.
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
            'readEvent' => $this->answers->event($this->states->read($instructor->publicId()), $instructor, $this->days->now()),
            'resetPracticeClass' => $this->reset($instructor, ($input['forTour'] ?? false) === true),
            'listEventRegistrations' => $this->registrants($instructor, $input),
            'listEventCheckIns' => $this->checkInList($instructor, $input),
            'listEventWalkInCodes' => $this->listed(EventWalkInCodeList::class, $this->answers->walkInCodes($this->states->read($instructor->publicId()), $instructor), $input),
            'listEventSignatureRequests' => $this->listed(SignatureRequestList::class, $this->answers->signatureRequests($this->states->read($instructor->publicId()), $instructor), $input),
            'listEventChangeRequests' => $this->listed(EventChangeRequestList::class, $this->answers->changeRequests($this->states->read($instructor->publicId()), $instructor), $input),
            'listEventTimeEntries' => $this->timeEntries($instructor, $input),
            'listEventCheckInTablets' => new CheckInTabletList([]),
            'listEventRegistrationMessages' => $this->messages($instructor, $id('eventRegistrationId'), $input),
            'listPersonReimbursementRequests' => $this->listed(ReimbursementRequestList::class, $this->answers->reimbursements($this->states->read($instructor->publicId()), $instructor), $input),
            'readCourse' => $this->answers->course($this->states->read($instructor->publicId())),
            'readEventRegistrationPhoto' => $this->photo($id('eventRegistrationId')),
            'checkInRegistration' => $this->checkIn($instructor, $caller, $input),
            'changeEventCheckIn' => $this->changeCheckIn($instructor, $id('eventCheckInId'), $input),
            'removeEventCheckIn' => $this->removeCheckIn($instructor, $id('eventCheckInId')),
            'markRegistrationNoShow' => $this->noShow($instructor, $caller, $id('eventRegistrationId'), $id('meetingId'), true),
            'clearRegistrationNoShow' => $this->noShow($instructor, $caller, $id('eventRegistrationId'), $id('meetingId'), false),
            'setRegistrationCompletion' => $this->completion($instructor, $id('eventRegistrationId'), $input),
            'clearRegistrationCompletion' => $this->completion($instructor, $id('eventRegistrationId'), null),
            'createSignatureRequest' => $this->signatureRequest($instructor, $id('eventCheckInId'), $input),
            'createEventWalkInCode' => $this->walkInCode($instructor),
            'startClass' => $this->time($instructor, 'started'),
            'endClass' => $this->time($instructor, 'ended'),
            'submitEventAttendance' => $this->submit($instructor),
            'requestEventChange' => $this->requestChange($instructor, $input),
            'withdrawEventChangeRequest' => $this->withdrawChange($instructor, $id('eventChangeRequestId')),
            'sendEventMessage' => $this->broadcast($instructor, $input),
            'sendRegistrationMessage' => $this->reply($instructor, $id('eventRegistrationId'), $input),
            'setEventLinks' => $this->links($instructor, $input),
            'changeCourseText' => $this->courseText($instructor, $input),
            'setCoursePicture' => $this->answers->course($this->pressed($instructor, static fn (array $state): array => $state)),
            'createReimbursementRequest' => $this->reimburse($instructor, $input),
            'withdrawReimbursementRequest' => $this->withdrawReimbursement($instructor, $id('reimbursementRequestId')),
            default => null,
        };
    }

    /**
     * A record of the practice class as the caller would be given it now, for the version tag a write sends in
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
        $change = PracticeIds::numberOf('Change', $id);
        $reimbursement = PracticeIds::numberOf('Reimburse', $id);

        return match (true) {
            $parameter === 'eventId' && $id === PracticeIds::EVENT => $this->answers->event($state, $instructor, $this->days->now()),
            $parameter === 'courseId' && $id === PracticeIds::COURSE => $this->answers->course($state),
            $parameter === 'eventRegistrationId' && $registration !== null && in_array($registration, PracticeAnswers::onRoster($state), true) => $this->answers->registrant($state, $registration),
            $parameter === 'eventCheckInId' && $checkIn !== null && PracticeAnswers::arrived($state, $checkIn) !== null => $this->answers->checkIn($state, $checkIn),
            $parameter === 'eventChangeRequestId' && $change !== null && isset($state['changes'][$change]) => $this->answers->changeRequest($state, $instructor, $change),
            $parameter === 'reimbursementRequestId' && $reimbursement !== null && isset($state['reimbursements'][$reimbursement]) => $this->answers->reimbursement($state, $instructor, $reimbursement),
            default => null,
        };
    }

    /**
     * Start over: what was pressed forgotten, and the class put either in the state it starts in, or, for the
     * tour, in the one state in which every control the card's tour lights is on the card at once. The meeting
     * started minutes ago and Start class is not pressed; the next scan answers that the person is not
     * registered, with the walk-in's offer, which the card shows once it scans; Person with guests is here with
     * all their guests; Person yet to sign arrived and waits to sign; Sample Person is not here yet. An event
     * walk-in code is the card's own to make, since only the client that makes one is given its secret.
     * Answered as readEvent answers the class.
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

        return $this->answers->event($state, $instructor, $now);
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
     * Whether a path names the practice class alone: each id one of the class's own, the class, its meeting, its
     * course, or a record of it whose type its parameter names, or the caller's own person. An id of another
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
                'eventId' => $value === PracticeIds::EVENT,
                'meetingId' => $value === PracticeIds::MEETING,
                'courseId' => $value === PracticeIds::COURSE,
                'eventRegistrationId' => PracticeRoster::ofRegistration($value) !== null,
                'eventCheckInId' => PracticeRoster::ofCheckIn($value) !== null,
                'eventChangeRequestId' => PracticeIds::numberOf('Change', $value) !== null,
                'reimbursementRequestId' => PracticeIds::numberOf('Reimburse', $value) !== null,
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
        $items = $this->answers->registrants($this->states->read($instructor->publicId()));

        return new RegistrantList($items, null, null, ...self::total($items, $input));
    }

    /**
     * The check-ins, at the class's one meeting or at every meeting; none at a meeting named that is not its.
     *
     * @param  Person  $instructor  Whose class.
     * @param  array<string, mixed>  $input  The query.
     */
    private function checkInList(Person $instructor, array $input): EventCheckInList
    {
        $meeting = $input['meetingId'] ?? null;
        $items = $meeting !== null && $meeting !== PracticeIds::MEETING ? [] : $this->answers->checkIns($this->states->read($instructor->publicId()));

        return new EventCheckInList($items, null, null, ...self::total($items, $input));
    }

    /**
     * The instructor's time entry.
     *
     * @param  Person  $instructor  Whose class.
     * @param  array<string, mixed>  $input  The query.
     */
    private function timeEntries(Person $instructor, array $input): TimeEntryList
    {
        $items = [$this->answers->timeEntry($this->states->read($instructor->publicId()), $instructor)];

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
        $items = $this->answers->messages($state, $key, $instructor);

        return new Page($items, null, null, ...self::total($items, $input));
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
        $path = PracticeAnswers::photoPath();
        $bytes = (string) file_get_contents($path);

        return new StoredFileDownload(new OpenedFile(PracticeIds::numbered('Photo', 1), StoredFileType::Png, strlen($bytes), hash('sha256', $bytes), new \SplFileObject($path, 'rb'), null), 'rosterPhoto.png');
    }

    /**
     * Check a person in by name, or answer a scan.
     *
     * @param  Person  $instructor  Whose class.
     * @param  Caller  $caller  Who is calling, to whom a refusal's check-in is written.
     * @param  array<string, mixed>  $input  The registration or the code scanned, the meeting, and whether they came late.
     */
    private function checkIn(Person $instructor, Caller $caller, array $input): object
    {
        if (($input['meetingId'] ?? null) !== PracticeIds::MEETING) {
            return EventBook::unknown('meetingId', 'It names no meeting on record.');
        }
        $scanned = isset($input['credential']);
        $registrationId = is_string($input['eventRegistrationId'] ?? null) ? $input['eventRegistrationId'] : '';
        $key = null;
        $refusal = null;
        $state = $this->pressed($instructor, function (array $state) use ($scanned, $registrationId, $input, &$key, &$refusal): array {
            if (PracticeAnswers::moment($state['submitted'] ?? null) !== null) {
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
                $refusal = EventBook::unknown('eventRegistrationId', 'It names no registration on record.');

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
            'otherClass' => CheckInScans::otherClassRefusal(self::OTHER_CLASS, $this->days->local($this->days->now())->modify('+1 day')),
            'canceled' => CheckIns::notValid(CheckIns::CANCELED),
            'notRegistered' => CheckInScans::notRegisteredRefusal(true),
            default => CheckInScans::notAccepted(CredentialNotAcceptedReason::CredentialUnknown),
        }];
    }

    /**
     * A person arrives at the meeting: checked in now where they have nothing left to sign, and otherwise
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
        $marks = PracticeAnswers::marks($state, $key);
        $now = $this->days->now()->getTimestamp();
        $signed = PracticeAnswers::stillToSign($state, $key) === [];
        if (PracticeAnswers::in($state, $key) !== null || (PracticeAnswers::arrived($state, $key) !== null && ! $signed)) {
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
        $in = PracticeAnswers::in($state, $key);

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
            return $key === null ? throw new \LogicException('A check-in of the practice class names its person.') : $this->answers->checkIn($state, $key);
        }
        if ($refusal->code !== RefusalCode::AlreadyCheckedIn || $key === null) {
            return $refusal;
        }

        return new Refusal($refusal->code, $refusal->message, $refusal->devMessage, checkIn: $this->writer->fields($this->answers->checkIn($state, $key), $caller));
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
            if ($key === null || PracticeAnswers::arrived($state, $key) === null) {
                return $state;
            }
            if (PracticeAnswers::moment($state['submitted'] ?? null) !== null) {
                $outcome = CheckIns::submitted();

                return $state;
            }
            $marks = PracticeAnswers::marks($state, $key);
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

        return is_string($outcome) ? $this->answers->checkIn($state, $outcome) : $outcome;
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
            if ($key === null || PracticeAnswers::arrived($state, $key) === null) {
                return $state;
            }
            if (PracticeAnswers::moment($state['submitted'] ?? null) !== null) {
                $outcome = CheckIns::submitted();

                return $state;
            }
            $marks = PracticeAnswers::marks($state, $key);
            unset($marks['arrived'], $marks['in'], $marks['late'], $marks['leftEarly'], $marks['guestsPresent'], $marks['credential'], $marks['completed']);
            $state['people'][$key] = $marks;
            $outcome = new Response('', 204);

            return $state;
        });

        return $outcome;
    }

    /**
     * Mark a person a no-show at the meeting, or clear the mark. A person checked in is not marked.
     *
     * @param  Person  $instructor  Whose class.
     * @param  Caller  $caller  Who is calling, to whom a refusal's check-in is written.
     * @param  string  $registrationId  The registration.
     * @param  string  $meetingId  The meeting.
     * @param  bool  $set  Whether to set it.
     */
    private function noShow(Person $instructor, Caller $caller, string $registrationId, string $meetingId, bool $set): ?object
    {
        if ($meetingId !== PracticeIds::MEETING) {
            return null;
        }
        $key = null;
        $refusal = null;
        $state = $this->pressed($instructor, function (array $state) use ($registrationId, $set, &$key, &$refusal): array {
            $key = $this->onRoster($state, $registrationId);
            if ($key === null) {
                return $state;
            }
            if (PracticeAnswers::moment($state['submitted'] ?? null) !== null) {
                $refusal = CheckIns::submitted();

                return $state;
            }
            if ($set && PracticeAnswers::arrived($state, $key) !== null) {
                $refusal = $this->already($state, $key);

                return $state;
            }
            $state['people'][$key] = [...PracticeAnswers::marks($state, $key), 'noShow' => $set];

            return $state;
        });
        if ($refusal !== null) {
            return $this->checkInOutcome($state, $caller, $key, $refusal);
        }

        return $key === null ? null : $this->answers->registrant($state, $key);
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
            if (PracticeAnswers::moment($state['submitted'] ?? null) !== null) {
                $outcome = CheckIns::submitted();

                return $state;
            }
            if (PracticeAnswers::in($state, $key) === null) {
                $outcome = Completions::notCheckedIn();

                return $state;
            }
            $marks = PracticeAnswers::marks($state, $key);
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

        return is_string($outcome) ? $this->answers->registrant($state, $outcome) : $outcome;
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
            if ($key === null || PracticeAnswers::arrived($state, $key) === null) {
                return $state;
            }
            if (PracticeAnswers::moment($state['submitted'] ?? null) !== null) {
                $outcome = SignatureRequests::submittedRefusal();

                return $state;
            }
            if (! PracticeAnswers::waits($state, $key) || PracticeAnswers::stillToSign($state, $key) === []) {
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

        return is_int($outcome) ? $this->answers->signatureRequest($state, $instructor, $outcome, withSecret: true) : $outcome;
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
        $sent = (int) (PracticeAnswers::marks($state, $key)['emailed'] ?? 0);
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
        $perEvent = max(1, $this->settings->integer(RegistrationSettings::SIGNATURE_REQUEST_EMAILS_PER_EVENT_PER_HOUR));
        $targets = self::emailTargets($key);
        if (count($inTheHour) + $targets <= $perEvent) {
            return null;
        }
        // Room is made as the oldest of the hour's links age out of it, as on a real class.
        $freed = count($inTheHour) + $targets - $perEvent;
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
        $marks = PracticeAnswers::marks($state, $key);
        $marks['emailed'] = (int) ($marks['emailed'] ?? 0) + 1;
        $state['people'][$key] = $marks;
        $emails = is_array($state['emails'] ?? null) ? $state['emails'] : [];
        $emails[] = [$this->days->now()->getTimestamp(), self::emailTargets($key)];
        $state['emails'] = $emails;

        return $state;
    }

    /**
     * Add a walk-in, or New code: an event walk-in code open, which is paid for at the next press.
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
        $this->made->countMade(RateLimitClass::EventWalkInCode, $instructor->publicId());

        return $this->answers->walkInCode($state, $instructor, $number, listed: false);
    }

    /**
     * Start class or End class: the moment kept the first time it is pressed, and the time entry answered.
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

        return $this->answers->timeEntry($state, $instructor);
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

        return $this->answers->event($state, $instructor, $this->days->now());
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
            $pending = PracticeAnswers::pendingChange($state);
            if ($pending !== null) {
                $outcome = EventChangeRequests::pendingRefusal($pending['id'], $pending['type']);

                return $state;
            }
            $changes = is_array($state['changes'] ?? null) ? $state['changes'] : [];
            $number = $changes === [] ? 1 : max(array_keys($changes)) + 1;
            $type = EventChangeRequestType::tryFrom((string) ($input['type'] ?? '')) ?? EventChangeRequestType::Cancel;
            $changes[$number] = [
                'type' => $type->value,
                'reason' => is_string($input['reason'] ?? null) ? $input['reason'] : null,
                'meetings' => $type === EventChangeRequestType::Move && is_array($input['meetings'] ?? null) ? array_values($input['meetings']) : [],
                'state' => EventChangeRequestState::Pending->value,
                'at' => $this->days->now()->getTimestamp(),
            ];
            $state['changes'] = $changes;
            $outcome = $number;

            return $state;
        });

        return is_int($outcome) ? $this->answers->changeRequest($state, $instructor, $outcome) : ($outcome ?? throw new \LogicException('A change request answers a request or a refusal.'));
    }

    /**
     * Withdraw the change request that waits.
     *
     * @param  Person  $instructor  Whose class.
     * @param  string  $changeId  The request.
     */
    private function withdrawChange(Person $instructor, string $changeId): ?object
    {
        $number = PracticeIds::numberOf('Change', $changeId);
        $found = false;
        $now = $this->days->now()->getTimestamp();
        $state = $this->pressed($instructor, static function (array $state) use ($number, $now, &$found): array {
            if ($number === null || ! isset($state['changes'][$number])) {
                return $state;
            }
            $found = true;
            if ($state['changes'][$number]['state'] === EventChangeRequestState::Pending->value) {
                $state['changes'][$number]['state'] = EventChangeRequestState::Withdrawn->value;
                $state['changes'][$number]['decided'] = $now;
            }

            return $state;
        });

        return $found && $number !== null ? $this->answers->changeRequest($state, $instructor, $number) : null;
    }

    /**
     * Message the class: a broadcast made, which sends nothing.
     *
     * @param  Person  $instructor  Whose class.
     * @param  array<string, mixed>  $input  The subject and the body.
     */
    private function broadcast(Person $instructor, array $input): object
    {
        $number = 0;
        $state = $this->pressed($instructor, static function (array $state) use (&$number): array {
            $number = (int) ($state['broadcasts'] ?? 0) + 1;
            $state['broadcasts'] = $number;

            return $state;
        });

        return $this->answers->broadcast(['subject' => $input['subject'] ?? '', 'body' => $input['body'] ?? '', 'at' => $this->days->now()->getTimestamp()], $number, $instructor, count(PracticeAnswers::onRoster($state)));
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
        foreach ($this->answers->messages($state, (string) $state['messages'][$number]['person'], $instructor) as $message) {
            if ($message->id->value === PracticeIds::numbered('Message', $number)) {
                return $message;
            }
        }

        throw new \LogicException('A reply sent is among the messages of its registration.');
    }

    /**
     * The refusal of a reply past the writer's number in the hour or the class's, by the same settings and in the
     * same words as a real class; null within both. Every reply on the practice class is the instructor's own.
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
        $links = array_values(array_map(static fn (array $link): array => ['title' => (string) $link['title'], 'address' => (string) $link['address']], is_array($input['links'] ?? null) ? $input['links'] : []));
        $state = $this->pressed($instructor, static function (array $state) use ($links): array {
            $state['links'] = $links;

            return $state;
        });

        return $this->answers->event($state, $instructor, $this->days->now());
    }

    /**
     * Edit the course: its description for the day.
     *
     * @param  Person  $instructor  Whose class.
     * @param  array<string, mixed>  $input  The description.
     */
    private function courseText(Person $instructor, array $input): object
    {
        $now = $this->days->now()->getTimestamp();
        $state = $this->pressed($instructor, static function (array $state) use ($input, $now): array {
            $state['course'] = ['description' => (string) ($input['description'] ?? ''), 'at' => $now];

            return $state;
        });

        return $this->answers->course($state);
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

        return $this->answers->reimbursement($state, $instructor, $number);
    }

    /**
     * Withdraw a reimbursement request that waits.
     *
     * @param  Person  $instructor  Whose class.
     * @param  string  $requestId  The request.
     */
    private function withdrawReimbursement(Person $instructor, string $requestId): ?object
    {
        $number = PracticeIds::numberOf('Reimburse', $requestId);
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

        return $found && $number !== null ? $this->answers->reimbursement($state, $instructor, $number) : null;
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

        return $key !== null && in_array($key, PracticeAnswers::onRoster($state), true) ? $key : null;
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
     * The event walk-in code moved one step, as at each other press: open, it is paid for, or runs out where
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
            if ($request['signedAt'] !== null || ! $newest || ! PracticeAnswers::waits($state, $key)) {
                continue;
            }
            $state['requests'][$number]['signedAt'] = $now;
            $marks = PracticeAnswers::marks($state, $key);
            $marks['signed'] = true;
            $marks['in'] = $now;
            $state['people'][$key] = $marks;
        }

        return $state;
    }
}
