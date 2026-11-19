<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\Services\Events\RosterActions;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/teaching/{eventId}/meetings/{meetingId}/attendanceSubmission`: Submit attendance, under a class's
 * roster (docs/design.md POR-12, EVT-10, EVT-24), with the form's idempotency key. Submitted or refused,
 * the browser goes back to the roster at that meeting, whose summary then says "Attendance submitted",
 * with the sentence that says so ({@see RosterActions::SUBMITTED}), or which shows the refusal beside
 * Submit attendance.
 */
final readonly class SubmitAttendance
{
    /**
     * @param  RosterActions  $actions  The roster's marks.
     * @param  UrlGenerator  $urls  The roster's address.
     */
    public function __construct(
        private RosterActions $actions,
        private UrlGenerator $urls,
    ) {}

    /**
     * The press.
     *
     * @param  Request  $request  The form.
     * @param  string  $eventId  The class.
     * @param  string  $meetingId  The meeting the roster shows.
     */
    public function __invoke(Request $request, string $eventId, string $meetingId): RedirectResponse
    {
        $card = $this->card($eventId, $meetingId);

        return $this->actions->submit($request, $eventId, $card, $card);
    }

    /**
     * The roster at the meeting.
     *
     * @param  string  $eventId  The class.
     * @param  string  $meetingId  The meeting.
     */
    private function card(string $eventId, string $meetingId): string
    {
        return $this->urls->route('portal.teaching.meeting', ['eventId' => $eventId, 'meetingId' => $meetingId]);
    }
}
