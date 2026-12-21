<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Portal\SigningCodePage;
use App\Services\Portal\TeachingSignatureRequests;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/sessions/{sessionId}/attendance/registrations/{registrationId}/signing-code`: one person's code to
 * sign on a session's roster on the admin's side (docs/design.md AGR-6, EVT-9), which Show code on their row or
 * their sheet opens in the kit's modal, a page of its own with script off: the teaching card's page of the code
 * ({@see SigningCodePage}) with this roster's routes, New code ({@see AttendanceMarks::requestSignature()}) coming
 * back here and Close ({@see AttendanceMarks::closeSigningCode()}) closing it. The session is read as the roster
 * reads it (`readSession`), and whether the admin may ask a code is the server's answer (`mayTakeAttendance`).
 */
final readonly class ShowAttendanceSigningCode
{
    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $responses  The page when the session cannot be read.
     * @param  CurrentPerson  $person  Who is calling.
     * @param  SigningCodePage  $page  The page.
     * @param  TeachingSignatureRequests  $signing  The codes kept.
     * @param  UrlGenerator  $urls  The roster's routes.
     */
    public function __construct(
        private ApiPool $pool,
        private AdminResponses $responses,
        private CurrentPerson $person,
        private SigningCodePage $page,
        private TeachingSignatureRequests $signing,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the document asked.
     * @param  string  $sessionId  The session.
     * @param  string  $registrationId  The registration.
     *
     * @throws NotFoundHttpException For a registration that is not a confirmed one of the session.
     */
    public function __invoke(Request $request, string $sessionId, string $registrationId): Response
    {
        $unopened = $this->responses->unlessRoleGrants('readSessionNeighbors', SigningCodePage::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $this->person->token();
        $this->signing->dropRunOut();
        $session = $this->pool->readSession($sessionId)->answer();
        if ($session instanceof Refusal) {
            return $this->responses->refusedPage($session, 'readSession', SigningCodePage::TITLE);
        }
        $at = ['sessionId' => $sessionId, 'registrationId' => $registrationId];

        return $this->page->page($request, $session, $registrationId,
            fn (string $checkInId): string => $this->urls->route('admin.sessions.attendance.signatureRequests', [...$at, 'checkInId' => $checkInId]),
            $this->urls->route('admin.sessions.attendance.signingCode.close', ['sessionId' => $sessionId]),
            $this->urls->route('admin.sessions.attendance', ['sessionId' => $sessionId]),
            'layouts.admin', $session->mayTakeAttendance === true);
    }
}
