<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\Services\Events\RosterActions;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/teaching/{eventId}/meetings/{meetingId}/scan`: a code scanned on a class's roster
 * (docs/design.md POR-12, EVT-9): checks in the person the code is the ticket of, at the meeting, and
 * goes back to the roster at that meeting, which draws the scan panel with the answer
 * ({@see RosterActions::scan()}). The code is passed on and kept nowhere.
 */
final readonly class ScanCode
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
     * The scan.
     *
     * @param  Request  $request  The form, with the code scanned.
     * @param  string  $eventId  The class.
     * @param  string  $meetingId  The meeting the roster shows.
     */
    public function __invoke(Request $request, string $eventId, string $meetingId): RedirectResponse
    {
        return $this->actions->scan($request, $eventId, $meetingId, $this->urls->route('portal.teaching.meeting', ['eventId' => $eventId, 'meetingId' => $meetingId]));
    }
}
