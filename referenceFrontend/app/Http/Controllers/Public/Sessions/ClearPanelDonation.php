<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Sessions;

use App\Services\Admin\FormOutcome;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /sessions/{sessionId}/donation`: "No donation" on the member's side of a session's panel
 * (docs/design.md PAY-18): the donation kept for the session is forgotten ({@see PanelChoices}), and the side
 * is drawn again from a fresh quote without it, for the people the form carries back, with the code kept.
 * It asks the server nothing. It acts in place ({@see ShowSession::YOURS}).
 */
final readonly class ClearPanelDonation
{
    /**
     * @param  PanelChoices  $choices  The donation kept for the session.
     * @param  FormOutcome  $outcome  Back to the page.
     * @param  UrlGenerator  $urls  The session's page.
     */
    public function __construct(
        private PanelChoices $choices,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Take the donation off.
     *
     * @param  Request  $request  The form, with who was ticked.
     * @param  string  $sessionId  The session's id, from the path.
     */
    public function __invoke(Request $request, string $sessionId): RedirectResponse
    {
        $this->choices->forgetDonation($sessionId);

        return $this->outcome->shown($request, $this->urls->route('sessions.show', ['sessionId' => $sessionId]), ShowSession::YOURS, $request->only(['who']));
    }
}
