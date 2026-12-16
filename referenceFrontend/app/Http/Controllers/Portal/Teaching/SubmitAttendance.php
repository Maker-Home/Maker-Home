<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\Services\Sessions\RosterActions;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/teaching/{sessionId}/attendance-submission`: Submit attendance, under a class's
 * roster (docs/design.md POR-12, EVT-10, EVT-24), with the form's idempotency key. Submitted or refused,
 * the browser goes back to the roster, whose summary then says "Attendance submitted",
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
     * @param  string  $sessionId  The class.
     */
    public function __invoke(Request $request, string $sessionId): RedirectResponse
    {
        $card = $this->card($sessionId);

        return $this->actions->submit($request, $sessionId, $card, $card);
    }

    /**
     * The roster.
     *
     * @param  string  $sessionId  The class.
     */
    private function card(string $sessionId): string
    {
        return $this->urls->route('portal.teaching.session', ['sessionId' => $sessionId]);
    }
}
