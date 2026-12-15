<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\Services\Events\RosterActions;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /portal/teaching/{eventId}/registrations/{eventRegistrationId}/checkIns/{eventCheckInId}`:
 * Undo a check-in, on a class's roster (docs/design.md POR-12, EVT-9), and go back to the roster. A
 * refusal of a press on the person's sheet goes back to the sheet ({@see ShowRosterPerson}).
 */
final readonly class RemoveCheckIn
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
     * @param  string  $eventRegistrationId  The registration.
     * @param  string  $eventCheckInId  The check-in.
     */
    public function __invoke(Request $request, string $eventId, string $eventRegistrationId, string $eventCheckInId): RedirectResponse
    {
        return $this->actions->removeCheckIn($request, $eventCheckInId, $eventRegistrationId, $this->card($eventId), $this->urls->route('portal.teaching.person', ['eventId' => $eventId, 'eventRegistrationId' => $eventRegistrationId]));
    }

    /**
     * The roster.
     *
     * @param  string  $eventId  The class.
     */
    private function card(string $eventId): string
    {
        return $this->urls->route('portal.teaching.class', ['eventId' => $eventId]);
    }
}
