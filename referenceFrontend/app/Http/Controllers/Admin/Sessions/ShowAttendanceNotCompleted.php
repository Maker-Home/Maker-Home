<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\Services\Admin\AdminResponses;
use App\Services\Sessions\RosterCompletion;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/sessions/{sessionId}/attendance/registrations/{registrationId}/did-not-complete`:
 * Did not complete on a session's roster on the admin's side (docs/design.md EVT-10), which the person's
 * sheet opens: the note for whoever teaches them next ({@see RosterCompletion::notCompletedPage()}). It is
 * sent to {@see AttendanceMarks::notComplete()}.
 */
final readonly class ShowAttendanceNotCompleted
{
    /**
     * @param  RosterCompletion  $completion  The form.
     * @param  AdminResponses  $responses  The page where the person's roles do not open sessions.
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
     * @param  string  $sessionId  The session.
     * @param  string  $registrationId  The registration.
     *
     * @throws NotFoundHttpException For a registration that is not a confirmed one of the session.
     */
    public function __invoke(Request $request, string $sessionId, string $registrationId): Response
    {
        $unopened = $this->responses->unlessRoleGrants('readSessionNeighbors', RosterCompletion::NOT_COMPLETED_TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $at = ['sessionId' => $sessionId, 'registrationId' => $registrationId];

        return $this->completion->notCompletedPage(
            $request,
            $sessionId,
            $registrationId,
            $this->urls->route('admin.sessions.attendance.notCompleted', $at),
            $this->urls->route('admin.sessions.attendance', ['sessionId' => $sessionId]),
            'layouts.admin',
        );
    }
}
