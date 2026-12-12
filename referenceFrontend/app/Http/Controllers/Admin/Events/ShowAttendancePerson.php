<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiPool;
use App\ApiClient\CalendarMeeting;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Events\RosterSheet;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Events\RosterLine;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/events/{eventId}/attendance/meetings/{meetingId}/registrations/{eventRegistrationId}`: one
 * person's sheet on an event's roster on the admin's side (docs/design.md EVT-9, EVT-10), which More on
 * their row opens: No-show and its Undo, Late, Left early, how many guests came and Undo check-in, each a
 * form to the route the row's marks always had ({@see AttendanceMarks}, {@see RosterSheet}). The event is read
 * as the roster reads it (`readEvent`); the acts are drawn as the roster draws its marks: to press where
 * the admin may take the attendance, and once it is submitted only for an admin who may manage events
 * (`changeEvent`, an instructor's mark included), and disabled with the kit's sentence for anyone else, and
 * the guests only while it is not submitted. For a person waiting to sign, while the event is not
 * canceled and its attendance not submitted, Email the link (`admin.events.attendance.signatureRequests`,
 * AGR-6), drawn disabled where the admin may not take the attendance. For a person here, Did not complete,
 * which opens its form ({@see ShowAttendanceNotCompleted}), or its Undo once marked (EVT-10).
 */
final readonly class ShowAttendancePerson
{
    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  RosterSheet  $sheet  The sheet.
     * @param  AdminResponses  $responses  The page when the event cannot be read.
     * @param  CurrentPerson  $person  Whether the admin may manage events.
     * @param  UrlGenerator  $urls  The roster's routes.
     * @param  IdempotencyKeys  $keys  The key Send carries.
     */
    public function __construct(
        private ApiPool $pool,
        private RosterSheet $sheet,
        private AdminResponses $responses,
        private CurrentPerson $person,
        private UrlGenerator $urls,
        private IdempotencyKeys $keys,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, for the key Send carries.
     * @param  string  $eventId  The event.
     * @param  string  $meetingId  The meeting the roster shows.
     * @param  string  $eventRegistrationId  The registration.
     *
     * @throws NotFoundHttpException For a meeting the event does not have, or a registration that is not a confirmed one of it.
     */
    public function __invoke(Request $request, string $eventId, string $meetingId, string $eventRegistrationId): Response
    {
        $unopened = $this->responses->unlessRoleGrants('readEventNeighbors', RosterSheet::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $this->person->token();
        $managed = $this->pool->readEvent($eventId)->answer();
        if ($managed instanceof Refusal) {
            return $this->responses->refusedPage($managed, 'readEvent', RosterSheet::TITLE);
        }
        $event = $managed;
        if (! in_array($meetingId, array_map(static fn (CalendarMeeting $meeting): string => $meeting->id, $event->meetings), true)) {
            throw new NotFoundHttpException('The event has no such meeting.');
        }
        $at = ['eventId' => $eventId, 'meetingId' => $meetingId, 'eventRegistrationId' => $eventRegistrationId];
        $submitted = $event->attendanceSubmittedAt !== null;
        $permitted = $managed->mayTakeAttendance === true && (! $submitted || $this->person->mayCall('changeEvent'));

        return $this->sheet->page($eventId, $meetingId, $eventRegistrationId, fn (RosterLine $line): array => [
            'checkIn' => $line->checkInId === null ? null : $this->urls->route('admin.events.attendance.checkIns', [...$at, 'eventCheckInId' => $line->checkInId]),
            'noShow' => $this->urls->route('admin.events.attendance.noShow', $at),
            'guestsChange' => ! $submitted,
            'email' => ! $submitted && $event->cancellation === null && $line->checkInId !== null ? [
                'action' => $this->urls->route('admin.events.attendance.signatureRequests', [...$at, 'eventCheckInId' => $line->checkInId]),
                'keyFor' => fn (string $form): string => $this->keys->forForm($request, $form),
                'permitted' => $managed->mayTakeAttendance === true,
            ] : null,
            'completion' => $this->urls->route('admin.events.attendance.completion.clear', $at),
            'notCompleted' => $this->urls->route('admin.events.attendance.notCompleted.show', $at),
            // The messages about the registration, with whom each went to (EVT-46).
            'messages' => $this->urls->route('admin.events.attendance.messages', $at),
        ], true, $this->urls->route('admin.events.attendance.meeting', ['eventId' => $eventId, 'meetingId' => $meetingId]), 'layouts.admin', $permitted);
    }
}
