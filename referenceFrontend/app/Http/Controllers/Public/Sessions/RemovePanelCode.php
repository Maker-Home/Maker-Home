<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Sessions;

use App\Services\Admin\FormOutcome;
use App\Support\Addresses\Addresses;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /sessions/{sessionId}/discount-code`: "Remove" under the discount code applied on the member's side of
 * a session's panel (docs/design.md PAY-17): the code kept for the session is forgotten ({@see PanelChoices}),
 * and the side is drawn again from a fresh quote without it, for the people the form carries back. It asks
 * the server nothing, since nothing was claimed. It acts in place, as Apply does ({@see ShowSession::YOURS}).
 */
final readonly class RemovePanelCode
{
    /**
     * @param  PanelChoices  $choices  The code kept for the session.
     * @param  FormOutcome  $outcome  Back to the session's page.
     * @param  Addresses  $addresses  The pages of a program and of a session.
     */
    public function __construct(
        private PanelChoices $choices,
        private FormOutcome $outcome,
        private Addresses $addresses,
    ) {}

    /**
     * Remove the code.
     *
     * @param  Request  $request  The form, with who was ticked.
     * @param  string  $sessionId  The session's id, from the path.
     */
    public function __invoke(Request $request, string $sessionId): RedirectResponse
    {
        $this->choices->forgetCode($sessionId);

        return $this->outcome->shown($request, $this->addresses->sessionById($sessionId), ShowSession::YOURS, $request->only(['who']));
    }
}
