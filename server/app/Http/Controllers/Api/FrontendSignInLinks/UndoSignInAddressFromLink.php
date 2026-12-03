<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendSignInLinks;

use App\Http\Requests\FrontendSignInLinks\UndoSignInAddressFromLinkRequest;
use App\Services\SignInPages\SignInFlows;
use App\Support\Refusal;
use App\Support\SignInPages\LinkActOutcome;

/**
 * Undo a person's own change of sign-in address from the link sent to the address it replaced, which the
 * browser opened on a first-party frontend (docs/design.md MEM-21, SEC-20, SEC-32, API-13, R95). The press
 * puts that address back, with the messages on it, ends every sign-in session of the person and uses up
 * their other links, in any browser; it signs nobody in, and afterwards the password that stood no longer
 * signs anyone in, until a reset link sets a new one. The answer is 204 with no body.
 *
 * A second press from the same browser moments later is answered as the first and undoes nothing again
 * (R96). The press names the opening its page showed: where another link was opened in the browser since,
 * it is refused `anotherLinkOpened` and nothing is changed. A browser in which no such link works, whose
 * link names a person who may no longer sign in, or whose change can no longer be undone, is answered
 * `linkNotWorking`. The operation keeps its own transactions, as the flow opens the press's. The press is
 * the flow's ({@see SignInFlows::undoSignInAddress()}), which the server's page runs too.
 */
final readonly class UndoSignInAddressFromLink
{
    /**
     * @param  SignInFlows  $flows  Presses the link.
     */
    public function __construct(private SignInFlows $flows) {}

    /**
     * Undo it.
     *
     * @param  UndoSignInAddressFromLinkRequest  $request  The opening pressed, on the browser's session.
     * @return null|Refusal No body; a refusal with code `anotherLinkOpened` or `linkNotWorking`.
     */
    public function __invoke(UndoSignInAddressFromLinkRequest $request): ?Refusal
    {
        $outcome = $this->flows->undoSignInAddress($request, $request->openingId());

        return $outcome instanceof LinkActOutcome ? null : $outcome;
    }
}
