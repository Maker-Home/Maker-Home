<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Portal\TeachingSignatureRequests;
use App\Services\Sessions\RosterActions;
use App\Services\Sessions\RosterSheet;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Sessions\RosterLine;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/sessions/{sessionId}/attendance/registrations/{registrationId}`: one
 * person's sheet on a session's roster on the admin's side (docs/design.md EVT-9, EVT-10), which More on
 * their row opens: No-show and its Undo, Late, Left early, how many guests came and Undo check-in, each a
 * form to the route the row's marks always had ({@see AttendanceMarks}, {@see RosterSheet}). The session is read
 * as the roster reads it (`readSession`); the acts are drawn as the roster draws its marks: to press where
 * the admin may take the attendance, and once it is submitted only for an admin who may manage sessions
 * (`changeSession`, an instructor's mark included), and disabled with the kit's sentence for anyone else, and
 * the guests only while it is not submitted. For a person waiting to sign, while the session is not
 * canceled and its attendance not submitted, Email the link (`admin.events.attendance.signatureRequests`,
 * AGR-6), drawn disabled where the admin may not take the attendance. For a person here, Did not complete,
 * which opens its form ({@see ShowAttendanceNotCompleted}), or its Undo once marked (EVT-10).
 */
final readonly class ShowAttendancePerson
{
    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  RosterSheet  $sheet  The sheet.
     * @param  AdminResponses  $responses  The page when the session cannot be read.
     * @param  CurrentPerson  $person  Whether the admin may manage sessions.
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
     * @param  string  $sessionId  The session.
     * @param  string  $registrationId  The registration.
     *
     * @throws NotFoundHttpException For a registration that is not a confirmed one of the session.
     */
    public function __invoke(Request $request, string $sessionId, string $registrationId): Response
    {
        $unopened = $this->responses->unlessRoleGrants('readSessionNeighbors', RosterSheet::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $this->person->token();
        $managed = $this->pool->readSession($sessionId)->answer();
        if ($managed instanceof Refusal) {
            return $this->responses->refusedPage($managed, 'readSession', RosterSheet::TITLE);
        }
        $session = $managed;
        $at = ['sessionId' => $sessionId, 'registrationId' => $registrationId];
        $submitted = $session->attendanceSubmittedAt !== null;
        $permitted = $managed->mayTakeAttendance === true && (! $submitted || $this->person->mayCall('changeSession'));

        return $this->sheet->page($sessionId, $registrationId, fn (RosterLine $line): array => [
            'checkIn' => $line->checkInId === null ? null : $this->urls->route('admin.sessions.attendance.checkIns', [...$at, 'checkInId' => $line->checkInId]),
            'noShow' => $this->urls->route('admin.sessions.attendance.noShow', $at),
            'guestsChange' => ! $submitted,
            'email' => ! $submitted && $session->cancellation === null && $line->checkInId !== null ? [
                'action' => $this->urls->route('admin.sessions.attendance.signatureRequests', [...$at, 'checkInId' => $line->checkInId]),
                'keyFor' => fn (string $form): string => $this->keys->forForm($request, $form),
                'codeAt' => fn (?string $documentId): string => $this->urls->route('admin.sessions.attendance.signingCode', [...$at, ...($documentId === null ? [] : [TeachingSignatureRequests::DOCUMENT => $documentId])]),
                'permitted' => $managed->mayTakeAttendance === true,
            ] : null,
            'completion' => $this->urls->route('admin.sessions.attendance.completion.clear', $at),
            'completionForm' => count($session->grantedCertifications ?? []) > 1 ? $this->urls->route('admin.sessions.attendance.completion.show', $at) : null,
            'notCompleted' => $this->urls->route('admin.sessions.attendance.notCompleted.show', $at),
            'arrive' => ['action' => $this->urls->route('admin.sessions.attendance.checkIn', $at), 'key' => $this->keys->forForm($request, RosterActions::form('checkIn', $registrationId))],
            // The messages about the registration, with whom each went to (EVT-46).
            'messages' => $this->urls->route('admin.sessions.attendance.messages', $at),
        ], true, $this->urls->route('admin.sessions.attendance', ['sessionId' => $sessionId]), 'layouts.admin', $permitted);
    }
}
