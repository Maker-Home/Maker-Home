<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Sessions\RosterCompletion;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/sessions/{sessionId}/attendance/registrations/{registrationId}/completion`:
 * Mark completed on a session's roster on the admin's side where its program grants more than one
 * certification (docs/design.md EVT-10, CERT-3): which of them the person earned, every one ticked to
 * start with ({@see RosterCompletion}). It is sent to {@see AttendanceMarks::complete()}. The session is
 * read as the roster reads it (`readSession`).
 */
final readonly class ShowAttendanceCompletion
{
    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  RosterCompletion  $completion  The form.
     * @param  AdminResponses  $responses  The page when the session cannot be read.
     * @param  UrlGenerator  $urls  The form's address and the roster's.
     */
    public function __construct(
        private ApiPool $pool,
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
        $unopened = $this->responses->unlessRoleGrants('readSessionNeighbors', RosterCompletion::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $managed = $this->pool->readSession($sessionId)->answer();
        if ($managed instanceof Refusal) {
            return $this->responses->refusedPage($managed, 'readSession', RosterCompletion::TITLE);
        }
        $at = ['sessionId' => $sessionId, 'registrationId' => $registrationId];

        return $this->completion->page(
            $request,
            $managed,
            $registrationId,
            $this->urls->route('admin.sessions.attendance.completion', $at),
            $this->urls->route('admin.sessions.attendance', ['sessionId' => $sessionId]),
            'layouts.admin',
        );
    }
}
