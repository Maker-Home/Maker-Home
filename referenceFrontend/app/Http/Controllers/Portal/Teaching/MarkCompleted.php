<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\Services\Events\RosterActions;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /portal/teaching/{eventId}/meetings/{meetingId}/registrations/{eventRegistrationId}/completion`: Mark
 * completed, on a class's roster (docs/design.md POR-12, EVT-10, CERT-3): from the row's own button the
 * person earns every certification the class's course grants once attendance is submitted, and from the
 * form that names them ({@see ShowMarkCompleted}) the ones ticked, a refusal going back to that form. Back
 * to the roster at that meeting.
 */
final readonly class MarkCompleted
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
        $form = $this->urls->route('portal.teaching.completion', ['eventId' => $eventId, 'meetingId' => $meetingId, 'eventRegistrationId' => $eventRegistrationId]);

        return $this->actions->complete($request, $eventRegistrationId, $this->card($eventId, $meetingId), $form);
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
