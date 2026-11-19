<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\Services\Events\RosterActions;
use App\Services\Portal\TeachingSignatureRequests;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The marks of an event's roster on the admin's side (docs/design.md EVT-9, EVT-10), under
 * `/admin/events/{eventId}/attendance/meetings/{meetingId}`: Check in, Late and Left early, how many
 * guests came, No-show and Mark completed, each with its Undo, Check ID and Photo, Show code to sign and
 * Email the link with Close of the code (AGR-6, {@see TeachingSignatureRequests}), and Submit attendance. Each calls its one operation
 * ({@see RosterActions}) and comes back to the roster at the meeting it was pressed at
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
     * @param  string  $eventId  The event.
     * @param  string  $meetingId  The meeting the roster shows.
     * @param  string  $eventRegistrationId  The registration.
     */
    public function checkIn(Request $request, string $eventId, string $meetingId, string $eventRegistrationId): RedirectResponse
    {
        return $this->actions->checkIn($request, $eventId, $meetingId, $eventRegistrationId, $this->roster($eventId, $meetingId));
    }

    /**
     * Late or Left early, or how many guests came: sets the one mark the form sends.
     *
     * @param  Request  $request  The form.
     * @param  string  $eventId  The event.
     * @param  string  $meetingId  The meeting the roster shows.
     * @param  string  $eventRegistrationId  The registration.
     * @param  string  $eventCheckInId  The check-in.
     */
    public function changeCheckIn(Request $request, string $eventId, string $meetingId, string $eventRegistrationId, string $eventCheckInId): RedirectResponse
    {
        return $this->actions->changeCheckIn($request, $eventCheckInId, $eventRegistrationId, $this->roster($eventId, $meetingId), $this->sheet($eventId, $meetingId, $eventRegistrationId));
    }

    /**
     * Undo a check-in.
     *
     * @param  Request  $request  The form.
     * @param  string  $eventId  The event.
     * @param  string  $meetingId  The meeting the roster shows.
     * @param  string  $eventRegistrationId  The registration.
     * @param  string  $eventCheckInId  The check-in.
     */
    public function removeCheckIn(Request $request, string $eventId, string $meetingId, string $eventRegistrationId, string $eventCheckInId): RedirectResponse
    {
        return $this->actions->removeCheckIn($request, $eventCheckInId, $eventRegistrationId, $this->roster($eventId, $meetingId), $this->sheet($eventId, $meetingId, $eventRegistrationId));
    }

    /**
     * No-show, at the meeting.
     *
     * @param  Request  $request  The form.
     * @param  string  $eventId  The event.
     * @param  string  $meetingId  The meeting the roster shows.
     * @param  string  $eventRegistrationId  The registration.
     */
    public function markNoShow(Request $request, string $eventId, string $meetingId, string $eventRegistrationId): RedirectResponse
    {
        return $this->actions->markNoShow($request, $eventRegistrationId, $meetingId, $this->roster($eventId, $meetingId), $this->sheet($eventId, $meetingId, $eventRegistrationId));
    }

    /**
     * Undo a no-show, at the meeting.
     *
     * @param  Request  $request  The form.
     * @param  string  $eventId  The event.
     * @param  string  $meetingId  The meeting the roster shows.
     * @param  string  $eventRegistrationId  The registration.
     */
    public function clearNoShow(Request $request, string $eventId, string $meetingId, string $eventRegistrationId): RedirectResponse
    {
        return $this->actions->clearNoShow($request, $eventRegistrationId, $meetingId, $this->roster($eventId, $meetingId), $this->sheet($eventId, $meetingId, $eventRegistrationId));
    }

    /**
     * Mark completed: from the row's own button, every certification the course grants; from the form
     * that names them ({@see ShowAttendanceCompletion}), the ones ticked, a refusal going back to it.
     *
     * @param  Request  $request  The form.
     * @param  string  $eventId  The event.
     * @param  string  $meetingId  The meeting the roster shows.
     * @param  string  $eventRegistrationId  The registration.
     */
    public function complete(Request $request, string $eventId, string $meetingId, string $eventRegistrationId): RedirectResponse
    {
        $form = $this->urls->route('admin.events.attendance.completion', ['eventId' => $eventId, 'meetingId' => $meetingId, 'eventRegistrationId' => $eventRegistrationId]);

        return $this->actions->complete($request, $eventRegistrationId, $this->roster($eventId, $meetingId), $form);
    }

    /**
     * Check ID: the check, then the photo where one was given; a refusal of the check goes back to its
     * form, and one of the photo to the photo's form ({@see ShowAttendanceIdentityCheck}).
     *
     * @param  Request  $request  The form.
     * @param  string  $eventId  The event.
     * @param  string  $meetingId  The meeting the roster shows.
     * @param  string  $eventRegistrationId  The registration.
     */
    public function checkIdentity(Request $request, string $eventId, string $meetingId, string $eventRegistrationId): RedirectResponse
    {
        $at = ['eventId' => $eventId, 'meetingId' => $meetingId, 'eventRegistrationId' => $eventRegistrationId];

        return $this->actions->checkIdentity($request, $eventRegistrationId, $this->roster($eventId, $meetingId),
            $this->urls->route('admin.events.attendance.identityCheck.show', $at), $this->urls->route('admin.events.attendance.orientationPhoto.show', $at));
    }

    /**
     * Photo: the orientation photo alone, a refusal going back to its form.
     *
     * @param  Request  $request  The form.
     * @param  string  $eventId  The event.
     * @param  string  $meetingId  The meeting the roster shows.
     * @param  string  $eventRegistrationId  The registration.
     */
    public function setOrientationPhoto(Request $request, string $eventId, string $meetingId, string $eventRegistrationId): RedirectResponse
    {
        $at = ['eventId' => $eventId, 'meetingId' => $meetingId, 'eventRegistrationId' => $eventRegistrationId];

        return $this->actions->setOrientationPhoto($request, $eventRegistrationId, $this->roster($eventId, $meetingId), $this->urls->route('admin.events.attendance.orientationPhoto.show', $at));
    }

    /**
     * Undo Completed.
     *
     * @param  Request  $request  The form.
     * @param  string  $eventId  The event.
     * @param  string  $meetingId  The meeting the roster shows.
     * @param  string  $eventRegistrationId  The registration.
     */
    public function clearCompletion(Request $request, string $eventId, string $meetingId, string $eventRegistrationId): RedirectResponse
    {
        return $this->actions->clearCompletion($request, $eventRegistrationId, $this->roster($eventId, $meetingId));
    }

    /**
     * Submit attendance, with the form's idempotency key: back to the roster at the meeting, whose own
     * line then says it is submitted, with the sentence that says so, which a press made in place says as
     * a notice; or the refusal.
     *
     * @param  Request  $request  The form.
     * @param  string  $eventId  The event.
     * @param  string  $meetingId  The meeting the roster shows.
     */
    public function submit(Request $request, string $eventId, string $meetingId): RedirectResponse
    {
        $roster = $this->roster($eventId, $meetingId);

        return $this->actions->submit($request, $eventId, $roster, $roster);
    }

    /**
     * Show code to sign, New code, or Send of Email the link: a signature request for the person waiting
     * on the waiver, back to the roster; a refusal of the email goes back to the person's sheet.
     *
     * @param  Request  $request  The form, with its idempotency key.
     * @param  string  $eventId  The event.
     * @param  string  $meetingId  The meeting the roster shows.
     * @param  string  $eventRegistrationId  The registration.
     * @param  string  $eventCheckInId  The check-in that waits on the waiver.
     */
    public function requestSignature(Request $request, string $eventId, string $meetingId, string $eventRegistrationId, string $eventCheckInId): RedirectResponse
    {
        return $this->signing->make($request, $eventId, $eventRegistrationId, $eventCheckInId, $this->roster($eventId, $meetingId), $this->sheet($eventId, $meetingId, $eventRegistrationId));
    }

    /**
     * Close of the code to sign: the code kept for the panel is forgotten, back to the roster.
     *
     * @param  string  $eventId  The event.
     * @param  string  $meetingId  The meeting the roster shows.
     */
    public function closeSigningCode(string $eventId, string $meetingId): RedirectResponse
    {
        return $this->signing->close($eventId, $this->roster($eventId, $meetingId));
    }

    /**
     * The sheet of one person on the roster at the meeting.
     *
     * @param  string  $eventId  The event.
     * @param  string  $meetingId  The meeting.
     * @param  string  $eventRegistrationId  The registration.
     */
    private function sheet(string $eventId, string $meetingId, string $eventRegistrationId): string
    {
        return $this->urls->route('admin.events.attendance.person', ['eventId' => $eventId, 'meetingId' => $meetingId, 'eventRegistrationId' => $eventRegistrationId]);
    }

    /**
     * The roster at the meeting.
     *
     * @param  string  $eventId  The event.
     * @param  string  $meetingId  The meeting.
     */
    private function roster(string $eventId, string $meetingId): string
    {
        return $this->urls->route('admin.events.attendance.meeting', ['eventId' => $eventId, 'meetingId' => $meetingId]);
    }
}
