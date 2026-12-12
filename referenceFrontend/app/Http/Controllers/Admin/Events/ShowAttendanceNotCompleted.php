<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\Services\Admin\AdminResponses;
use App\Services\Events\RosterCompletion;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/events/{eventId}/attendance/meetings/{meetingId}/registrations/{eventRegistrationId}/didNotComplete`:
 * Did not complete on an event's roster on the admin's side (docs/design.md EVT-10), which the person's
 * sheet opens: the note for whoever teaches them next ({@see RosterCompletion::notCompletedPage()}). It is
 * sent to {@see AttendanceMarks::notComplete()}.
 */
final readonly class ShowAttendanceNotCompleted
{
    /**
     * @param  RosterCompletion  $completion  The form.
     * @param  AdminResponses  $responses  The page where the person's roles do not open events.
     * @param  UrlGenerator  $urls  The form's address and the roster's.
     */
    public function __construct(
        private RosterCompletion $completion,
        private AdminResponses $responses,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The page's request, with what the last sending of its form left.
     * @param  string  $eventId  The event.
     * @param  string  $meetingId  The meeting the roster shows.
     * @param  string  $eventRegistrationId  The registration.
     *
     * @throws NotFoundHttpException For a registration that is not a confirmed one of the event.
     */
    public function __invoke(Request $request, string $eventId, string $meetingId, string $eventRegistrationId): Response
    {
        $unopened = $this->responses->unlessRoleGrants('readEventNeighbors', RosterCompletion::NOT_COMPLETED_TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $at = ['eventId' => $eventId, 'meetingId' => $meetingId, 'eventRegistrationId' => $eventRegistrationId];

        return $this->completion->notCompletedPage(
            $request,
            $eventId,
            $eventRegistrationId,
            $this->urls->route('admin.events.attendance.notCompleted', $at),
            $this->urls->route('admin.events.attendance.meeting', ['eventId' => $eventId, 'meetingId' => $meetingId]),
            'layouts.admin',
        );
    }
}
