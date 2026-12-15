<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendSignIn;

use App\Http\Requests\FrontendSignIn\SignInWithPasskeyRequest;
use App\Http\Resources\FrontendSignIn\FrontendSignIn;
use App\Services\SignInPages\SignInFlows;
use App\Support\Api\RefusalResponse;
use App\Support\Refusal;

/**
 * Sign a browser in with a passkey alone, answering the challenge {@see BeginPasskeySignIn} kept in the
 * browser's session at the server, for the browser whose handle the call states (docs/design.md SEC-70,
 * SEC-2, SEC-16, SEC-20, API-13, P12), exactly as the server's sign-in page does it.
 *
 * The flow the page runs decides everything, and this operation answers its state. The challenge is taken
 * out for this one answer. The answer is counted by the browser's source before it is checked, outside
 * any transaction, so it stays counted when the call is refused; past the free tries a further one waits,
 * as a wrong password does. A browser is also held to the frontend key's own number of password checks a
 * minute. The answer passes only where the passkey is one of the frontend's address that signs its person
 * in by itself, its user handle names that person, the authenticator verified the person, and the
 * signature over the challenge is right; any other answer is refused in the one way, never saying which
 * part was wrong.
 *
 * Signed in, the answer is `signedIn` and the browser's handle is new: the passkey stands for both
 * factors, no second factor is asked, and the frontend asks for the one-time code next
 * ({@see IssueSignInCode}). The sign-in session records the passkey as the way it was proven. No token is
 * answered here.
 */
final readonly class SignInWithPasskey
{
    /**
     * @param  SignInFlows  $flows  The sign-in flows the server's pages run.
     */
    public function __construct(private SignInFlows $flows) {}

    /**
     * Check the answer and sign in.
     *
     * @param  SignInWithPasskeyRequest  $request  The browser's answer, on the browser's session.
     * @return FrontendSignIn|Refusal|RefusalResponse A refusal with code `signInRefused` for an answer that signs nobody in,
     *                                                the same for each reason; `overLimit` while a wait after wrong answers runs,
     *                                                with `Retry-After`, or past the key's number of password checks.
     *
     * @throws \RuntimeException When a change of the person's factors holds their lock past the wait.
     */
    public function __invoke(SignInWithPasskeyRequest $request): FrontendSignIn|Refusal|RefusalResponse
    {
        $outcome = $this->flows->byPasskey($request, $request->answer());
        if ($outcome instanceof Refusal || $outcome instanceof RefusalResponse) {
            return $outcome;
        }

        return FrontendSignIn::of($outcome);
    }
}
