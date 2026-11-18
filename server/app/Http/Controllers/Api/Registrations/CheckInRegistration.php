<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\Registrations\CheckInRegistrationRequest;
use App\Http\Resources\Registrations\EventCheckIn as CheckInAnswer;
use App\Models\Events\Event;
use App\Models\Registrations\EventCheckIn;
use App\Services\Events\EventBook;
use App\Services\Registrations\CheckIns;
use App\Services\Registrations\RegistrationAnswers;
use App\Services\Registrations\RegistrationReader;
use App\Services\Registrations\RosterReach;
use App\Support\Api\AnswerWriter;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Check a person in at a meeting of a class by hand (docs/design.md EVT-9, AGR-6, POR-12), called by the
 * teacher card and the roster's page when an instructor of the class, or an admin who takes attendance,
 * taps a name. The registration must be the class's and confirmed, and the meeting the class's, on a day
 * that has come. A person not current in the waiver the class asks is marked as arrived, and is checked in
 * the moment they sign. A person marked a no-show at that meeting is checked in all the same, and the mark
 * is cleared. Once attendance is submitted only an admin who manages events checks anyone in.
 */
final readonly class CheckInRegistration
{
    /**
     * @param  RegistrationReader  $registrations  Finds the registration.
     * @param  CheckIns  $checkIns  Checks it in.
     * @param  RegistrationAnswers  $answers  The answer.
     * @param  RosterReach  $reach  Whether the caller is given the person, and manages events.
     * @param  AnswerWriter  $writer  Writes the check-in a refusal carries.
     */
    public function __construct(
        private RegistrationReader $registrations,
        private CheckIns $checkIns,
        private RegistrationAnswers $answers,
        private RosterReach $reach,
        private AnswerWriter $writer,
    ) {}

    /**
     * Check them in.
     *
     * @param  CheckInRegistrationRequest  $request  The registration, the meeting and whether they came late.
     * @param  Event  $eventId  The class the path names.
     * @return CheckInAnswer|Refusal A refusal: `unknownReference` naming the field of a registration or a
     *                               meeting not on record; `eventCanceled`; `attendanceSubmitted`;
     *                               `registrationNotValid` saying which; `alreadyCheckedIn` carrying the
     *                               check-in.
     */
    public function __invoke(CheckInRegistrationRequest $request, Event $eventId): CheckInAnswer|Refusal
    {
        $registration = $this->registrations->find($request->eventRegistrationId());
        if ($registration === null) {
            return EventBook::unknown('eventRegistrationId', 'It names no registration on record.');
        }
        $caller = Caller::of($request);
        // A person the caller is not given is answered as a registration not on record (R129).
        if ($this->reach->shown($caller, $eventId, [$registration]) === []) {
            return EventBook::unknown('eventRegistrationId', 'It names no registration on record.');
        }
        $meeting = $this->checkIns->meeting($request->meetingId());
        if ($meeting === null) {
            return EventBook::unknown('meetingId', 'It names no meeting on record.');
        }
        $checkIn = $this->checkIns->checkIn($eventId, $registration, $meeting, $request->late(), $this->reach->manages($caller, $eventId));
        if ($checkIn instanceof EventCheckIn) {
            return $this->answers->checkIns($eventId, [$checkIn])[0];
        }
        $found = $checkIn->code === RefusalCode::AlreadyCheckedIn ? $this->checkIns->at($registration, $meeting) : null;

        return $found === null ? $checkIn : new Refusal($checkIn->code, $checkIn->message, $checkIn->devMessage, checkIn: $this->writer->fields($this->answers->checkIns($eventId, [$found])[0], $caller));
    }
}
