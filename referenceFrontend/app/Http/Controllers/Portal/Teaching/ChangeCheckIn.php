<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\Services\Events\RosterActions;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /portal/teaching/{eventId}/meetings/{meetingId}/registrations/{eventRegistrationId}/checkIns/{eventCheckInId}`:
 * Late, Left early or how many guests came, on a class's roster (docs/design.md POR-12, EVT-9): sets or clears the one mark the
 * form sends, and goes back to the roster at that meeting. A refusal of a press on the person's sheet goes back to the sheet ({@see ShowRosterPerson}).
 */
final readonly class ChangeCheckIn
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
     * @param  string  $eventRegistrationId  The registration.
     * @param  string  $eventCheckInId  The check-in.
     */
    public function __invoke(Request $request, string $eventId, string $meetingId, string $eventRegistrationId, string $eventCheckInId): RedirectResponse
    {
        return $this->actions->changeCheckIn($request, $eventCheckInId, $eventRegistrationId, $this->card($eventId, $meetingId), $this->urls->route('portal.teaching.person', ['eventId' => $eventId, 'meetingId' => $meetingId, 'eventRegistrationId' => $eventRegistrationId]));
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
