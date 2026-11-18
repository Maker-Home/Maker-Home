<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\Services\Events\RosterActions;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/teaching/{eventId}/meetings/{meetingId}/registrations/{eventRegistrationId}/identityCheck`
 * and `PUT …/orientationPhoto`: Check ID and Photo, on a class's roster (docs/design.md POR-12, CERT-15,
 * MEM-18), each sent from its form ({@see ShowIdentityCheck}) and calling the roster's marks
 * ({@see RosterActions}). Done, back to the roster at that meeting; a refusal, back to the form.
 */
final readonly class IdentityCheckMarks
{
    /**
     * @param  RosterActions  $actions  The roster's marks.
     * @param  UrlGenerator  $urls  The roster's address and the forms'.
     */
    public function __construct(
        private RosterActions $actions,
        private UrlGenerator $urls,
    ) {}

    /**
     * Check ID: the check, then the photo where one was given.
     *
     * @param  Request  $request  The form.
     * @param  string  $eventId  The class.
     * @param  string  $meetingId  The meeting the roster shows.
     * @param  string  $eventRegistrationId  The registration.
     */
    public function check(Request $request, string $eventId, string $meetingId, string $eventRegistrationId): RedirectResponse
    {
        $at = ['eventId' => $eventId, 'meetingId' => $meetingId, 'eventRegistrationId' => $eventRegistrationId];

        return $this->actions->checkIdentity($request, $eventRegistrationId, $this->card($eventId, $meetingId),
            $this->urls->route('portal.teaching.identityCheck.show', $at), $this->urls->route('portal.teaching.orientationPhoto.show', $at));
    }

    /**
     * Photo: the orientation photo alone.
     *
     * @param  Request  $request  The form.
     * @param  string  $eventId  The class.
     * @param  string  $meetingId  The meeting the roster shows.
     * @param  string  $eventRegistrationId  The registration.
     */
    public function photo(Request $request, string $eventId, string $meetingId, string $eventRegistrationId): RedirectResponse
    {
        $at = ['eventId' => $eventId, 'meetingId' => $meetingId, 'eventRegistrationId' => $eventRegistrationId];

        return $this->actions->setOrientationPhoto($request, $eventRegistrationId, $this->card($eventId, $meetingId), $this->urls->route('portal.teaching.orientationPhoto.show', $at));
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
