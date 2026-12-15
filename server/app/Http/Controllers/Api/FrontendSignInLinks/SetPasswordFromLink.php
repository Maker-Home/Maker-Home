<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendSignInLinks;

use App\Http\Requests\FrontendSignInLinks\SetPasswordFromLinkRequest;
use App\Http\Resources\FrontendSignIn\FrontendSignIn;
use App\Services\SignInPages\SignInFlows;
use App\Support\Refusal;
use App\Support\SignInPages\SignInOutcome;

/**
 * Set a new password from the reset link, or a first password from the set-up link, the browser opened on
 * a first-party frontend (docs/design.md SEC-2, SEC-20, SEC-21, MEM-4, OPS-31, R96, R141): of the least
 * length the person's account asks, with no rule about types of character. Setting it uses the link up,
 * sets the password, ends every other browser's sign-in session of the person and signs this browser in,
 * in one transaction, and is answered `signedIn` with a new handle. A set-up link that was emailed
 * confirms the address it went to, while that is still the person's sign-in address.
 *
 * A person who has a second factor gives it first, in this browser, for this link: until they have, the
 * answer is `secondFactorNeeded`, nothing is changed and the link stays unused, so the mailbox alone
 * never replaces a password. A password the account does not take is `invalidArgument` naming `password`, with
 * nothing changed. A second press moments later sets nothing again and is answered as the first. The
 * call names the opening its page showed: where another link was opened in the browser since, in another
 * tab or by another site sending the browser to its own link, it is refused `anotherLinkOpened` and
 * nothing is changed, so a password is never set for a link the person was not shown. A browser in which
 * no set-up or reset link works, or whose link names a person who may no longer sign in, is
 * answered `linkNotWorking`. The operation keeps its own transactions, as the flow opens the press's.
 * Setting it is the flow's ({@see SignInFlows::setPassword()}), which the server's pages run too.
 *
 * While a challenge plugin is on, the call is sent with a passing answer to the challenge of signing in
 * (`readSignInChallenge`), and is refused `challengeNeeded` without one, with nothing else done; where
 * the answer cannot be judged it is refused `unavailable` (SEC-15).
 */
final readonly class SetPasswordFromLink
{
    /**
     * @param  SignInFlows  $flows  Sets the password.
     */
    public function __construct(private SignInFlows $flows) {}

    /**
     * Set it.
     *
     * @param  SetPasswordFromLinkRequest  $request  The password chosen, and the opening it is for.
     * @return FrontendSignIn|Refusal A refusal with code `invalidArgument` naming `password`, `anotherLinkOpened`, or
     *                                `linkNotWorking`; `challengeNeeded` or `unavailable` for the challenge.
     */
    public function __invoke(SetPasswordFromLinkRequest $request): FrontendSignIn|Refusal
    {
        $outcome = $this->flows->setPassword($request, $request->password(), $request->openingId(), $request->challengeAnswer());

        return $outcome instanceof SignInOutcome ? FrontendSignIn::of($outcome) : $outcome;
    }
}
