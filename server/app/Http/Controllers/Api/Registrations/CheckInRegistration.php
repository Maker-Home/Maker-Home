<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\Registrations\CheckInRegistrationRequest;
use App\Http\Resources\Registrations\EventCheckIn as CheckInAnswer;
use App\Models\Events\Event;
use App\Models\Registrations\EventCheckIn;
use App\Models\Registrations\Registration;
use App\Services\Events\EventBook;
use App\Services\Registrations\CheckIns;
use App\Services\Registrations\CheckInScans;
use App\Services\Registrations\RegistrationAnswers;
use App\Services\Registrations\RegistrationReader;
use App\Services\Registrations\RosterReach;
use App\Support\Api\AnswerWriter;
use App\Support\Api\Caller;
use App\Support\Refusal;
use App\Support\Registrations\ScannedRegistration;

/**
 * Check a person in at a meeting of a class (docs/design.md EVT-9, AGR-6, POR-12), called by the teacher
 * card and the roster's page when an instructor of the class, or an admin who takes attendance, taps a
 * name or scans the code a person shows: a member's badge, or the pass of a nonmember's confirmation. The
 * registration must be the class's and confirmed, and the meeting the class's, on a day that has come. A
 * person not current in the waiver the class asks is marked as arrived, and is checked in the moment they
 * sign. A person marked a no-show at that meeting is checked in all the same, and the mark is cleared.
 * Once attendance is submitted only an admin who manages events checks anyone in.
 *
 * A scan is answered as a tap on the person's name is, and the check-in keeps the type of code scanned. A
 * badge is used once, so the same code scanned twice at once checks in once. A code of a person who is not
 * registered for the class is answered `notRegistered`, with whether a seat is free for them to register
 * themselves; a code that is nobody's or does not work now, `credentialNotAccepted` with its reason; and a
 * pass of another class, `registrationNotValid` naming that class where the caller may read it. Neither of
 * the first two names anyone. A scan names a person only where a tap on their name would. Codes that belong
 * to nobody are capped for the caller by the hour and by the day, and past either are answered `overLimit`.
 */
final readonly class CheckInRegistration
{
    /**
     * @param  RegistrationReader  $registrations  Finds the registration.
     * @param  CheckIns  $checkIns  Checks it in.
     * @param  RegistrationAnswers  $answers  The answer.
     * @param  RosterReach  $reach  Whether the caller is given the person, and manages events.
     * @param  AnswerWriter  $writer  Writes the check-in a refusal carries.
     * @param  CheckInScans  $scans  The registration a scanned code names.
     */
    public function __construct(
        private RegistrationReader $registrations,
        private CheckIns $checkIns,
        private RegistrationAnswers $answers,
        private RosterReach $reach,
        private AnswerWriter $writer,
        private CheckInScans $scans,
    ) {}

    /**
     * Check them in.
     *
     * @param  CheckInRegistrationRequest  $request  The registration or the code scanned, the meeting and whether they came late.
     * @param  Event  $eventId  The class the path names.
     * @return CheckInAnswer|Refusal A refusal: `unknownReference` naming the field of a registration or a
     *                               meeting not on record; `eventCanceled`; `attendanceSubmitted`;
     *                               `registrationNotValid` saying which; `alreadyCheckedIn` carrying the
     *                               check-in; for a scan, `notRegistered`, `credentialNotAccepted` and
     *                               `overLimit`.
     */
    public function __invoke(CheckInRegistrationRequest $request, Event $eventId): CheckInAnswer|Refusal
    {
        $caller = Caller::of($request);
        $credential = $request->credential();
        $found = $credential === null ? $this->tapped($request, $caller, $eventId) : null;
        if ($found instanceof Refusal) {
            return $found;
        }
        $meeting = $this->checkIns->meeting($request->meetingId());
        if ($meeting === null) {
            return EventBook::unknown('meetingId', 'It names no meeting on record.');
        }
        // A code is scanned only once the meeting is known, since a badge's code is used by its scan.
        $found ??= $this->scans->registrationOf($caller, $eventId, (string) $credential);
        if ($found instanceof Refusal) {
            return $found;
        }
        [$registration, $scanned] = $found instanceof ScannedRegistration ? [$found->registration, $found->type] : [$found, null];
        $checkIn = $this->checkIns->checkIn($eventId, $registration, $meeting, $request->late(), $this->reach->manages($caller, $eventId), $scanned);
        if ($checkIn instanceof EventCheckIn) {
            return $this->answers->checkIns($eventId, [$checkIn])[0];
        }
        $standing = $checkIn->code === RefusalCode::AlreadyCheckedIn ? $this->checkIns->at($registration, $meeting) : null;

        return $standing === null ? $checkIn : new Refusal($checkIn->code, $checkIn->message, $checkIn->devMessage, checkIn: $this->writer->fields($this->answers->checkIns($eventId, [$standing])[0], $caller));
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
        if ($registration === null || $this->reach->shown($caller, $event, [$registration]) === []) {
            return EventBook::unknown('eventRegistrationId', 'It names no registration on record.');
        }

        return $registration;
    }
}
