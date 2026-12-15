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
 * `/admin/events/{eventId}/attendance`: Check in, Late and Left early, how many
 * guests came, No-show, Mark completed and Did not complete, each with its Undo, Show code to sign and Email the link
 * with Close of the code (AGR-6, {@see TeachingSignatureRequests}), and Submit attendance. Each calls its one operation
 * ({@see RosterActions}) and comes back to the roster it was pressed at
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
     * @param  string  $eventRegistrationId  The registration.
     */
    public function checkIn(Request $request, string $eventId, string $eventRegistrationId): RedirectResponse
    {
        return $this->actions->checkIn($request, $eventId, $eventRegistrationId, $this->roster($eventId));
    }

    /**
     * Late or Left early, or how many guests came: sets the one mark the form sends.
     *
     * @param  Request  $request  The form.
     * @param  string  $eventId  The event.
     * @param  string  $eventRegistrationId  The registration.
     * @param  string  $eventCheckInId  The check-in.
     */
    public function changeCheckIn(Request $request, string $eventId, string $eventRegistrationId, string $eventCheckInId): RedirectResponse
    {
        return $this->actions->changeCheckIn($request, $eventCheckInId, $eventRegistrationId, $this->roster($eventId), $this->sheet($eventId, $eventRegistrationId));
    }

    /**
     * Undo a check-in.
     *
     * @param  Request  $request  The form.
     * @param  string  $eventId  The event.
     * @param  string  $eventRegistrationId  The registration.
     * @param  string  $eventCheckInId  The check-in.
     */
    public function removeCheckIn(Request $request, string $eventId, string $eventRegistrationId, string $eventCheckInId): RedirectResponse
    {
        return $this->actions->removeCheckIn($request, $eventCheckInId, $eventRegistrationId, $this->roster($eventId), $this->sheet($eventId, $eventRegistrationId));
    }

    /**
     * No-show.
     *
     * @param  Request  $request  The form.
     * @param  string  $eventId  The event.
     * @param  string  $eventRegistrationId  The registration.
     */
    public function markNoShow(Request $request, string $eventId, string $eventRegistrationId): RedirectResponse
    {
        return $this->actions->markNoShow($request, $eventRegistrationId, $this->roster($eventId), $this->sheet($eventId, $eventRegistrationId));
    }

    /**
     * Undo a no-show.
     *
     * @param  Request  $request  The form.
     * @param  string  $eventId  The event.
     * @param  string  $eventRegistrationId  The registration.
     */
    public function clearNoShow(Request $request, string $eventId, string $eventRegistrationId): RedirectResponse
    {
        return $this->actions->clearNoShow($request, $eventRegistrationId, $this->roster($eventId), $this->sheet($eventId, $eventRegistrationId));
    }

    /**
     * Mark completed: from the row's own button, every certification the course grants; from the form
     * that names them ({@see ShowAttendanceCompletion}), the ones ticked, a refusal going back to it.
     *
     * @param  Request  $request  The form.
     * @param  string  $eventId  The event.
     * @param  string  $eventRegistrationId  The registration.
     */
    public function complete(Request $request, string $eventId, string $eventRegistrationId): RedirectResponse
    {
        $form = $this->urls->route('admin.events.attendance.completion', ['eventId' => $eventId, 'eventRegistrationId' => $eventRegistrationId]);

        return $this->actions->complete($request, $eventRegistrationId, $this->roster($eventId), $form);
    }

    /**
     * Did not complete, with its note, sent from its form ({@see ShowAttendanceNotCompleted}), a refusal
     * going back to it.
     *
     * @param  Request  $request  The form.
     * @param  string  $eventId  The event.
     * @param  string  $eventRegistrationId  The registration.
     */
    public function notComplete(Request $request, string $eventId, string $eventRegistrationId): RedirectResponse
    {
        $form = $this->urls->route('admin.events.attendance.notCompleted.show', ['eventId' => $eventId, 'eventRegistrationId' => $eventRegistrationId]);

        return $this->actions->notComplete($request, $eventRegistrationId, $this->roster($eventId), $form);
    }

    /**
     * Undo Completed, or Did not complete.
     *
     * @param  Request  $request  The form.
     * @param  string  $eventId  The event.
     * @param  string  $eventRegistrationId  The registration.
     */
    public function clearCompletion(Request $request, string $eventId, string $eventRegistrationId): RedirectResponse
    {
        return $this->actions->clearCompletion($request, $eventRegistrationId, $this->roster($eventId));
    }

    /**
     * Submit attendance, with the form's idempotency key: back to the roster, whose own
     * line then says it is submitted, with the sentence that says so, which a press made in place says as
     * a notice; or the refusal.
     *
     * @param  Request  $request  The form.
     * @param  string  $eventId  The event.
     */
    public function submit(Request $request, string $eventId): RedirectResponse
    {
        $roster = $this->roster($eventId);

        return $this->actions->submit($request, $eventId, $roster, $roster);
    }

    /**
     * Show code to sign, New code, or Send of Email the link: a signature request for the person waiting
     * to sign, back to the roster; a refusal of the email goes back to the person's sheet.
     *
     * @param  Request  $request  The form, with its idempotency key.
     * @param  string  $eventId  The event.
     * @param  string  $eventRegistrationId  The registration.
     * @param  string  $eventCheckInId  The check-in that waits to sign.
     */
    public function requestSignature(Request $request, string $eventId, string $eventRegistrationId, string $eventCheckInId): RedirectResponse
    {
        return $this->signing->make($request, $eventId, $eventRegistrationId, $eventCheckInId, $this->roster($eventId), $this->sheet($eventId, $eventRegistrationId));
    }

    /**
     * Close of the code to sign: the code kept for the panel is forgotten, back to the roster.
     *
     * @param  string  $eventId  The event.
     */
    public function closeSigningCode(string $eventId): RedirectResponse
    {
        return $this->signing->close($eventId, $this->roster($eventId));
    }

    /**
     * The sheet of one person on the roster.
     *
     * @param  string  $eventId  The event.
     * @param  string  $eventRegistrationId  The registration.
     */
    private function sheet(string $eventId, string $eventRegistrationId): string
    {
        return $this->urls->route('admin.events.attendance.person', ['eventId' => $eventId, 'eventRegistrationId' => $eventRegistrationId]);
    }

    /**
     * The roster.
     *
     * @param  string  $eventId  The event.
     */
    private function roster(string $eventId): string
    {
        return $this->urls->route('admin.events.attendance', ['eventId' => $eventId]);
    }
}
