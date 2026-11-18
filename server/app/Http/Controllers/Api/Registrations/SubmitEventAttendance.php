<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Contracts\People\PersonRecords;
use App\Http\Resources\Calendar\CalendarEvent;
use App\Models\Events\Event;
use App\Services\Events\EventAnswers;
use App\Services\Events\EventAudiences;
use App\Services\Registrations\AttendanceSubmissions;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Submit a class's attendance (docs/design.md EVT-10, CERT-3, POR-12), the last act of the teacher card,
 * by an instructor of the class or an admin who takes attendance, from the start of its last meeting. It
 * closes its attendance: each person marked completed completes it, `registration.completed` is
 * announced, and each certification they earned is granted with the class as its source, and what the
 * class's course refreshes is renewed for those who hold it, due or expired. What a grant refuses for one
 * person stops nothing else. It is refused while a person marked completed in a class whose course grants
 * a certification that requires an ID check has no check on record (CERT-15), and while a person is paying
 * for a seat with an event walk-in code (EVT-40). From then only an admin who manages events changes a mark. A repeat is
 * answered as it stands and changes nothing. The answer is the event, as its page reads it, with when its
 * attendance was submitted, even where the caller's right over the class ended with the submission.
 */
final readonly class SubmitEventAttendance
{
    /**
     * @param  AttendanceSubmissions  $submissions  Submits it.
     * @param  EventAnswers  $answers  The answer.
     * @param  EventAudiences  $audiences  Which price the caller would pay.
     * @param  PersonRecords  $people  The caller.
     */
    public function __construct(
        private AttendanceSubmissions $submissions,
        private EventAnswers $answers,
        private EventAudiences $audiences,
        private PersonRecords $people,
    ) {}

    /**
     * Submit it.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  Event  $eventId  The class the path names.
     * @return CalendarEvent|Refusal A refusal: `eventCanceled`; `lastMeetingNotStarted`;
     *                               `paymentUnderWay` while a person is paying for a seat with a walk-in
     *                               code; `identityCheckNeeded` naming each registration marked completed whose
     *                               person's ID check is not on record.
     */
    public function __invoke(Request $request, Event $eventId): CalendarEvent|Refusal
    {
        $caller = Caller::of($request);
        $by = $caller->personId === null ? null : $this->people->find($caller->personId->value);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $submitted = $this->submissions->submit($eventId, $by, $caller);
        if ($submitted instanceof Refusal) {
            return $submitted;
        }

        return $this->answers->calendar([$submitted], $this->audiences->viewerOf($caller), $by, byId: true, asking: $caller, submitted: true)[0];
    }
}
