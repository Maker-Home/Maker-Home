<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendSignInLinks;

use App\Http\Requests\FrontendSignInLinks\ConfirmSignInAddressFromLinkRequest;
use App\Services\SignInPages\SignInFlows;
use App\Support\FirstParty\FirstPartyLanding;
use App\Support\Refusal;
use App\Support\SignInPages\LinkActOutcome;

/**
 * Confirm a new sign-in address from the link sent to it, which the browser opened on a first-party
 * frontend (docs/design.md MEM-21, SEC-16, SEC-32, API-13). The press makes the change, in any browser,
 * and signs nobody in; once it is made, a notice goes to the old address, and for the person's own change
 * the link that undoes it, which lands on this frontend. A change to an address another person signs in
 * with is answered as one that was made, so the answer never tells who else is on file. The answer is 204
 * with no body.
 *
 * A second press from the same browser moments later is answered as the first and confirms nothing again
 * (R96). The press names the opening its page showed: where another link was opened in the browser since,
 * it is refused `anotherLinkOpened` and nothing is changed. A browser in which no such link works, whose
 * link names a person who may no longer sign in, or whose change can no longer be made, is answered
 * `linkNotWorking`. The operation keeps its own transactions, as the flow opens the press's. The press is
 * the flow's ({@see SignInFlows::confirmSignInAddress()}), which the server's page runs too.
 */
final readonly class ConfirmSignInAddressFromLink
{
    /**
     * @param  SignInFlows  $flows  Presses the link.
     * @param  FirstPartyLanding  $landing  The frontend's origin, which the undo's link lands on.
     */
    public function __construct(
        private SignInFlows $flows,
        private FirstPartyLanding $landing,
    ) {}

    /**
     * Confirm it.
     *
     * @param  ConfirmSignInAddressFromLinkRequest  $request  The opening pressed, on the browser's session.
     * @return null|Refusal No body; a refusal with code `anotherLinkOpened` or `linkNotWorking`.
     */
    public function __invoke(ConfirmSignInAddressFromLinkRequest $request): ?Refusal
    {
        $outcome = $this->flows->confirmSignInAddress($request, $request->openingId(), $this->landing->of($request));

        return $outcome instanceof LinkActOutcome ? null : $outcome;
    }
}
