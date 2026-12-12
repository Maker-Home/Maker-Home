<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\Registrations\CheckInRegistrationRequest;
use App\Http\Resources\Registrations\EventCheckIn as CheckInResource;
use App\Models\Events\Event;
use App\Models\Registrations\EventCheckIn;
use App\Models\Registrations\Registration;
use App\Services\Events\EventRepository;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\Registrations\CheckIns;
use App\Services\Registrations\CheckInScans;
use App\Services\Registrations\RegistrationReader;
use App\Services\Registrations\RegistrationResources;
use App\Services\Registrations\RosterAuthorization;
use App\Support\Api\Caller;
use App\Support\Api\ResponseWriter;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use App\Support\Registrations\ScannedRegistration;
use Psr\Log\LoggerInterface;

/**
 * Check a person in at a meeting of a class (docs/design.md EVT-9, AGR-6, POR-12, HW-11), called by the
 * teacher card and the roster's page when an instructor of the class, or an admin who checks people in to
 * every class, taps a name or scans the code a person shows, and by a check-in tablet pointed at the class
 * for a scan or a name found as it is typed: a member's badge, or the pass of a nonmember's confirmation. The
 * registration must be the class's and confirmed, and the meeting the class's. A check-in is taken without
 * a word from the organization's minutes before the meeting starts; one earlier is answered `tooEarly`,
 * with the meeting's time, and taken once it is sent again with `allowEarly`, or, where the organization
 * refuses an early one outright, `registrationNotValid` saying when it can be taken (EVT-9). A
 * person not current in everything the class asks to be signed is marked as arrived, and is checked in the
 * moment they sign; a second check-in of a person waiting checks them in once what is asked no longer holds
 * them, and is otherwise answered `alreadyCheckedIn`. A person marked a no-show at that meeting is checked in all the same, and the mark is cleared.
 * Once attendance is submitted only an admin who manages events checks anyone in. The check-in records who
 * made it: the person a token names, or a check-in tablet's key, or any key that calls alone, as the key.
 *
 * A scan is answered as a tap on the person's name is, and the check-in keeps the type of code scanned. A
 * scan takes a badge's code and a class pass and nothing else. It uses a badge's code only where it checks
 * the person in, so the same code scanned twice at once checks in once, and a code whose scan was refused
 * is as it was before it was shown. A code of a person who is not registered for the class is answered
 * `notRegistered`, with whether they could register themselves now; a code that is nobody's, of another
 * type, or does not work now, `credentialNotAccepted` with its reason; a pass of another class,
 * `registrationNotValid` naming that class where the caller may read it; and the badge of a person on the
 * waiting list, `registrationNotValid` saying so where the caller would be named them. Neither of the
 * first two names anyone. A scan names a person only where a tap on their name would. Each refusal is
 * a failure of the check-in class, and past its number every call of the caller, a scan or a tap, is
 * answered `overLimit` with the time to wait until the minute ends, whoever's code it is. Each refused scan writes a log line with its refusal's code, and never anything of the code scanned.
 */
final readonly class CheckInRegistration
{
    /**
     * @param  RegistrationReader  $registrations  Finds the registration.
     * @param  CheckIns  $checkIns  Checks it in.
     * @param  RegistrationResources  $resources  The answer.
     * @param  RosterAuthorization  $authorization  Whether the caller is given the person, and manages events.
     * @param  ResponseWriter  $writer  Writes the check-in a refusal carries.
     * @param  CheckInScans  $scans  The registration a scanned code names.
     * @param  LoggerInterface  $log  Where a refused scan is logged.
     * @param  ActedByCaller  $actors  Who the caller acts as, which the check-in records.
     */
    public function __construct(
        private RegistrationReader $registrations,
        private CheckIns $checkIns,
        private RegistrationResources $resources,
        private RosterAuthorization $authorization,
        private ResponseWriter $writer,
        private CheckInScans $scans,
        private LoggerInterface $log,
        private ActedByCaller $actors,
    ) {}

    /**
     * Check them in.
     *
     * @param  CheckInRegistrationRequest  $request  The registration or the code scanned, the meeting, whether they came late and whether an early one is taken.
     * @param  Event  $eventId  The class the path names.
     * @return CheckInResource|Refusal A refusal: `unknownReference` naming the field of a registration or a
     *                                 meeting not on record; `eventCanceled`; `attendanceSubmitted`;
     *                                 `tooEarly`; `registrationNotValid` saying which; `alreadyCheckedIn`
     *                                 carrying the check-in; for a scan, `notRegistered` and
     *                                 `credentialNotAccepted`.
     */
    public function __invoke(CheckInRegistrationRequest $request, Event $eventId): CheckInResource|Refusal
    {
        $caller = Caller::of($request);
        $by = $this->actors->of($caller);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $credential = $request->credential();
        $found = $credential === null ? $this->tapped($request, $caller, $eventId) : null;
        if ($found instanceof Refusal) {
            return $found;
        }
        $meeting = $this->checkIns->meeting($request->meetingId());
        if ($meeting === null) {
            return EventRepository::unknown('meetingId', 'It names no meeting on record.');
        }
        // A code is scanned only once the meeting is known.
        $found ??= $this->scans->registrationOf($caller, $eventId, (string) $credential);
        if ($found instanceof Refusal) {
            $this->refusedScan($eventId, $found);

            return $found;
        }
        [$registration, $scanned] = $found instanceof ScannedRegistration ? [$found->registration, $found->type] : [$found, null];
        $checkIn = $this->checkIns->checkIn($eventId, $registration, $meeting, $request->late(), $this->authorization->manages($caller, $eventId), $by, $scanned, $request->allowEarly());
        if ($checkIn instanceof EventCheckIn) {
            return $this->resources->checkIns($eventId, [$checkIn])[0];
        }
        if ($scanned !== null) {
            $this->refusedScan($eventId, $checkIn);
        }
        $standing = $checkIn->code === RefusalCode::AlreadyCheckedIn ? $this->checkIns->at($registration, $meeting) : null;

        return $standing === null ? $checkIn : new Refusal($checkIn->code, $checkIn->message, $checkIn->devMessage, checkIn: $this->writer->fields($this->resources->checkIns($eventId, [$standing])[0], $caller));
    }

    /**
     * Log a scan refused, by its refusal's code and, for a code not taken, its reason: never the text, a
     * digest of it, or the person.
     *
     * @param  Event  $event  The class.
     * @param  Refusal  $refusal  The refusal.
     */
    private function refusedScan(Event $event, Refusal $refusal): void
    {
        $this->log->warning('Scan refused at a check-in', [
            'eventId' => $event->public_id,
            'code' => $refusal->codeText(),
            ...($refusal->reason === null ? [] : ['reason' => $refusal->reason->value]),
        ]);
    }

    /**
     * The registration of a name tapped, where the caller is given its person.
     *
     * @param  CheckInRegistrationRequest  $request  The input, which names the registration.
     * @param  Caller  $caller  Who is calling.
     * @param  Event  $event  The class the path names.
     * @return Registration|Refusal A refusal with code `unknownReference` for a registration not on record,
     *                              or one whose person the caller is not given (R129).
     */
    private function tapped(CheckInRegistrationRequest $request, Caller $caller, Event $event): Registration|Refusal
    {
        $registration = $this->registrations->find((string) $request->eventRegistrationId());
        // A person the caller is not given is answered as a registration not on record (R129).
        if ($registration === null || $this->authorization->shown($caller, $event, [$registration]) === []) {
            return EventRepository::unknown('eventRegistrationId', 'It names no registration on record.');
        }

        return $registration;
    }
}
