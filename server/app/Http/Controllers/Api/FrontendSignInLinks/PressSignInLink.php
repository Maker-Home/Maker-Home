<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendSignInLinks;

use App\Http\Requests\FrontendSignInLinks\PressSignInLinkRequest;
use App\Http\Resources\FrontendSignIn\FrontendSignIn;
use App\Services\SignInPages\SignInFlows;
use App\Support\Refusal;
use App\Support\SignInPages\SignInOutcome;

/**
 * Press the sign-in link the browser opened on a first-party frontend (docs/design.md SEC-20, SEC-32,
 * R96): it signs in the browser that presses it, never the one that asked for it. The link is used up and
 * the sign-in goes on from the factor it proved, in one transaction, so a link signs in once. The answer
 * is `signedIn`, with a new handle, or `secondFactorNeeded` for a person who has a second factor, with
 * nothing signed in until it is given.
 *
 * A second press from the same browser moments later, after the first or crossing it, is answered as the
 * first, signed in to the session the first started, whether it comes with the handle the first answered
 * or the one the first came with (R96). The press names the opening its page showed: where another link
 * was opened in the browser since, in another tab or by another site sending the browser to its own link,
 * it is refused `anotherLinkOpened` and nothing is changed, so a press never signs the browser in as a
 * person the page did not name (S-13). A browser in which no sign-in link works and none was pressed
 * moments ago, or whose link names a person who may no longer sign in, is answered `linkNotWorking`. The
 * operation keeps its own transactions, as the flow opens the press's. The press is the flow's
 * ({@see SignInFlows::pressLink()}), which the server's pages run too.
 */
final readonly class PressSignInLink
{
    /**
     * @param  SignInFlows  $flows  Presses the link.
     */
    public function __construct(private SignInFlows $flows) {}

    /**
     * Press it.
     *
     * @param  PressSignInLinkRequest  $request  The opening pressed, on the browser's session.
     * @return FrontendSignIn|Refusal A refusal with code `anotherLinkOpened` or `linkNotWorking`.
     */
    public function __invoke(PressSignInLinkRequest $request): FrontendSignIn|Refusal
    {
        $outcome = $this->flows->pressLink($request, $request->openingId());

        return $outcome instanceof SignInOutcome ? FrontendSignIn::of($outcome) : $outcome;
    }
}
