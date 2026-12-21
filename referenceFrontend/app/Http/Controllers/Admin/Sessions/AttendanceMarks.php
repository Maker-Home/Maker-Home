<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\Services\Portal\TeachingSignatureRequests;
use App\Services\Sessions\RosterActions;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The marks of a session's roster on the admin's side (docs/design.md EVT-9, EVT-10), under
 * `/admin/sessions/{sessionId}/attendance`: Check in, Late and Left early, how many
 * guests came, No-show, Mark completed and Did not complete, each with its Undo, New code and Close on the page of a
 * person's code to sign and Email the link (AGR-6, {@see TeachingSignatureRequests}), and Submit attendance. Each calls
 * its one operation ({@see RosterActions}) and comes back to the roster it was pressed at, New code to the code's page
 * ({@see ShowAttendance}), with a refusal in the server's words where there is one; a refusal of a press
 * on the person's sheet goes back to the sheet ({@see ShowAttendancePerson}).
 */
final readonly class AttendanceMarks
{
    /**
     * @param  RosterActions  $actions  The roster's marks.
     * @param  UrlGenerator  $urls  The roster's address.
     * @param  TeachingSignatureRequests  $signing  The roster's signature requests.
     */
    public function __construct(
        private RosterActions $actions,
        private UrlGenerator $urls,
        private TeachingSignatureRequests $signing,
    ) {}

    /**
     * Check in, with the form's idempotency key.
     *
     * @param  Request  $request  The form.
     * @param  string  $sessionId  The session.
     * @param  string  $registrationId  The registration.
     */
    public function checkIn(Request $request, string $sessionId, string $registrationId): RedirectResponse
    {
        return $this->actions->checkIn($request, $sessionId, $registrationId, $this->roster($sessionId), $this->sheet($sessionId, $registrationId));
    }

    /**
     * Late or Left early, or how many guests came: sets the one mark the form sends.
     *
     * @param  Request  $request  The form.
     * @param  string  $sessionId  The session.
     * @param  string  $registrationId  The registration.
     * @param  string  $checkInId  The check-in.
     */
    public function changeCheckIn(Request $request, string $sessionId, string $registrationId, string $checkInId): RedirectResponse
    {
        return $this->actions->changeCheckIn($request, $checkInId, $registrationId, $this->roster($sessionId), $this->sheet($sessionId, $registrationId));
    }

    /**
     * Undo a check-in.
     *
     * @param  Request  $request  The form.
     * @param  string  $sessionId  The session.
     * @param  string  $registrationId  The registration.
     * @param  string  $checkInId  The check-in.
     */
    public function removeCheckIn(Request $request, string $sessionId, string $registrationId, string $checkInId): RedirectResponse
    {
        return $this->actions->removeCheckIn($request, $checkInId, $registrationId, $this->roster($sessionId), $this->sheet($sessionId, $registrationId));
    }

    /**
     * No-show.
     *
     * @param  Request  $request  The form.
     * @param  string  $sessionId  The session.
     * @param  string  $registrationId  The registration.
     */
    public function markNoShow(Request $request, string $sessionId, string $registrationId): RedirectResponse
    {
        return $this->actions->markNoShow($request, $registrationId, $this->roster($sessionId), $this->sheet($sessionId, $registrationId));
    }

    /**
     * Undo a no-show.
     *
     * @param  Request  $request  The form.
     * @param  string  $sessionId  The session.
     * @param  string  $registrationId  The registration.
     */
    public function clearNoShow(Request $request, string $sessionId, string $registrationId): RedirectResponse
    {
        return $this->actions->clearNoShow($request, $registrationId, $this->roster($sessionId), $this->sheet($sessionId, $registrationId));
    }

    /**
     * Mark completed: from the row's own button, every certification the program grants; from the form
     * that names them ({@see ShowAttendanceCompletion}), the ones ticked, a refusal going back to it.
     *
     * @param  Request  $request  The form.
     * @param  string  $sessionId  The session.
     * @param  string  $registrationId  The registration.
     */
    public function complete(Request $request, string $sessionId, string $registrationId): RedirectResponse
    {
        $form = $this->urls->route('admin.sessions.attendance.completion', ['sessionId' => $sessionId, 'registrationId' => $registrationId]);

        return $this->actions->complete($request, $registrationId, $this->roster($sessionId), $form);
    }

    /**
     * Did not complete, with its note, sent from its form ({@see ShowAttendanceNotCompleted}), a refusal
     * going back to it.
     *
     * @param  Request  $request  The form.
     * @param  string  $sessionId  The session.
     * @param  string  $registrationId  The registration.
     */
    public function notComplete(Request $request, string $sessionId, string $registrationId): RedirectResponse
    {
        $form = $this->urls->route('admin.sessions.attendance.notCompleted.show', ['sessionId' => $sessionId, 'registrationId' => $registrationId]);

        return $this->actions->notComplete($request, $registrationId, $this->roster($sessionId), $form);
    }

    /**
     * Undo Completed, or Did not complete.
     *
     * @param  Request  $request  The form.
     * @param  string  $sessionId  The session.
     * @param  string  $registrationId  The registration.
     */
    public function clearCompletion(Request $request, string $sessionId, string $registrationId): RedirectResponse
    {
        return $this->actions->clearCompletion($request, $registrationId, $this->roster($sessionId));
    }

    /**
     * Submit attendance, with the form's idempotency key: back to the roster, whose own
     * line then says it is submitted, with the sentence that says so, which a press made in place says as
     * a notice; or the refusal.
     *
     * @param  Request  $request  The form.
     * @param  string  $sessionId  The session.
     */
    public function submit(Request $request, string $sessionId): RedirectResponse
    {
        $roster = $this->roster($sessionId);

        return $this->actions->submit($request, $sessionId, $roster, $roster);
    }

    /**
     * New code on the page of a person's code to sign, or Send of Email the link: a signature request for
     * the person waiting to sign, a code back to the code's page ({@see ShowAttendanceSigningCode}), an email
     * back to the roster, or to the person's sheet with a refusal.
     *
     * @param  Request  $request  The form, with its idempotency key.
     * @param  string  $sessionId  The session.
     * @param  string  $registrationId  The registration.
     * @param  string  $checkInId  The check-in that waits to sign.
     */
    public function requestSignature(Request $request, string $sessionId, string $registrationId, string $checkInId): RedirectResponse
    {
        $person = ['sessionId' => $sessionId, 'registrationId' => $registrationId];

        return $this->signing->make($request, $sessionId, $registrationId, $checkInId, $this->roster($sessionId), $this->sheet($sessionId, $registrationId),
            fn (?string $documentId): string => $this->urls->route('admin.sessions.attendance.signingCode', $documentId === null ? $person : [...$person, TeachingSignatureRequests::DOCUMENT => $documentId]));
    }

    /**
     * Close of the code to sign: the code kept for the panel is forgotten, back to the roster.
     *
     * @param  string  $sessionId  The session.
     */
    public function closeSigningCode(string $sessionId): RedirectResponse
    {
        return $this->signing->close($sessionId, $this->roster($sessionId));
    }

    /**
     * The sheet of one person on the roster.
     *
     * @param  string  $sessionId  The session.
     * @param  string  $registrationId  The registration.
     */
    private function sheet(string $sessionId, string $registrationId): string
    {
        return $this->urls->route('admin.sessions.attendance.person', ['sessionId' => $sessionId, 'registrationId' => $registrationId]);
    }

    /**
     * The roster.
     *
     * @param  string  $sessionId  The session.
     */
    private function roster(string $sessionId): string
    {
        return $this->urls->route('admin.sessions.attendance', ['sessionId' => $sessionId]);
    }
}
