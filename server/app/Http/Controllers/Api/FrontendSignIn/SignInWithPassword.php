<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendSignIn;

use App\Enums\FrontendSignIn\FrontendSignInState;
use App\Enums\SignInPages\LinkType;
use App\Http\Requests\FrontendSignIn\SignInWithPasswordRequest;
use App\Http\Resources\FrontendSignIn\FrontendSignIn;
use App\Http\Resources\FrontendSignInLinks\OpenedSignInLink;
use App\Services\SignInPages\SignInFlows;
use App\Support\Api\RefusalResponse;
use App\Support\Refusal;
use App\Support\SignInPages\LinkDetails;
use App\Support\SignInPages\OpenedLink;

/**
 * Sign a browser in with the address and the password a person typed on a first-party frontend
 * (docs/design.md API-13, SEC-2, SEC-16, SEC-20, SEC-63, SEC-69, R97, R99): the browser the stated handle
 * names is signed in, or a second factor is asked next, exactly as the server's sign-in page does it.
 *
 * The flow the page runs decides everything, and this operation answers its state. A wrong guess is
 * counted for the address and the browser's source before it is checked, outside any transaction, so it
 * stays counted when the call is refused; past the free guesses a further one waits, and past the day's
 * ceiling for the address only a browser that signed in with it before is checked. A refusal never says
 * which part was wrong, and is the same for an address on file and one that is not, for a person
 * suspended or merged away, and for a person with no password. A browser not known to the address typed
 * is also held to the frontend key's own number of password checks a minute.
 *
 * Signed in, the answer is `signedIn` and the browser's handle is new: the frontend asks for its one-time
 * code next ({@see IssueSignInCode}). With a second factor to give, it is `secondFactorNeeded`, and nothing
 * is signed in until the step is answered. A temporary password an admin set that still stands signs nobody
 * in: the answer is `newPasswordNeeded`, with the link it opened in the browser, as `openSignInLink` answers
 * one, and the frontend asks the new password by `setPasswordFromLink`, naming that opening, after the link's
 * second factor's step where the link says so. The handle the call came with names nothing once the browser is
 * signed in, and no note of it is kept: a call that states it is never signed in to the new sign-in
 * session. So where this answer never reaches the frontend, no retry finds the sign-in: the next call is
 * answered as for a browser not signed in, the person signs in again, and the sign-in session nobody holds
 * ends by its idle time. No token is answered here. On a developer's machine the sample
 * admin signs in with its short name and the sample password, as on the page.
 *
 * While a challenge plugin is on, the call is sent with a passing answer to the challenge of signing in
 * (`readSignInChallenge`), and is refused `challengeNeeded` without one, with nothing else done; where
 * the answer cannot be judged it is refused `unavailable` (SEC-15).
 */
final readonly class SignInWithPassword
{
    /**
     * @param  SignInFlows  $flows  The sign-in flows the server's pages run.
     */
    public function __construct(private SignInFlows $flows) {}

    /**
     * Check the password and go on.
     *
     * @param  SignInWithPasswordRequest  $request  The address and the password typed, on the browser's session.
     * @return FrontendSignIn|Refusal|RefusalResponse A refusal with code `signInRefused` for an address and a
     *                                                password that do not go together; `passwordTooShort` for a right password shorter than the
     *                                                account now asks, which a reset link replaces; `overLimit` while a wait after wrong passwords
     *                                                runs, with `Retry-After`, past the day's ceiling for the address, or past the key's number of
     *                                                password checks. Each is the same for an address on file and one that is not.
     *                                                `challengeNeeded` or `unavailable` for the challenge, with the password not checked.
     *
     * @throws \LogicException When the link a temporary password opened is not open in the browser just after.
     */
    public function __invoke(SignInWithPasswordRequest $request): FrontendSignIn|Refusal|RefusalResponse
    {
        $outcome = $this->flows->byPassword($request, $request->address(), $request->password(), $request->challengeAnswer());
        if ($outcome instanceof Refusal || $outcome instanceof RefusalResponse) {
            return $outcome;
        }
        if ($outcome->state !== FrontendSignInState::NewPasswordNeeded) {
            return FrontendSignIn::of($outcome);
        }
        $details = $this->flows->getOpenedDetails($request, LinkType::TemporaryPassword);
        $openingId = OpenedLink::openingOf($request->session());
        if (! $details instanceof LinkDetails || $openingId === null) {
            throw new \LogicException('A temporary password that stands opens its link in the browser it was typed in.');
        }

        return FrontendSignIn::of($outcome, OpenedSignInLink::of($details, $openingId));
    }
}
