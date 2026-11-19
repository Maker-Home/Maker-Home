<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\Services\Events\RosterActions;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /portal/teaching/{eventId}/meetings/{meetingId}/registrations/{eventRegistrationId}/noShow`: No-show, on a
 * class's roster (docs/design.md POR-12, EVT-9): marks the person a no-show at the meeting, and goes back to
 * the roster at that meeting. A refusal of a press on the person's sheet goes back to the sheet ({@see ShowRosterPerson}).
 */
final readonly class MarkNoShow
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
     */
    public function __invoke(Request $request, string $eventId, string $meetingId, string $eventRegistrationId): RedirectResponse
    {
        return $this->actions->markNoShow($request, $eventRegistrationId, $meetingId, $this->card($eventId, $meetingId), $this->urls->route('portal.teaching.person', ['eventId' => $eventId, 'meetingId' => $meetingId, 'eventRegistrationId' => $eventRegistrationId]));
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
