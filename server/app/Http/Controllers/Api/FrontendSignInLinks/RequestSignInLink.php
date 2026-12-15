<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendSignInLinks;

use App\Http\Requests\FrontendSignInLinks\RequestSignInLinkRequest;
use App\Services\SignInPages\SignInFlows;
use App\Support\Api\RefusalResponse;
use App\Support\FirstParty\FirstPartyLanding;
use App\Support\Refusal;

/**
 * Ask for a sign-in link or a link that sets a new password, for an address a person typed on a
 * first-party frontend (docs/design.md SEC-16, SEC-20, SEC-63, R79, R271). The answer is 202 with no body,
 * at once and the same for every address, on file or not: whether a link goes is decided by a worker, as
 * for a link asked on the server's sign-in pages. A link that goes lands on the frontend that asked, at
 * its page for links on the origin it stated while that is still a first-party frontend's when the link is
 * sent, and works once, in the browser it is opened and pressed in.
 *
 * A link asked here is held to the same numbers for one address as one asked on the server's pages, and
 * spends them: a minute's, an hour's and a day's, with one link an interval that is never refused, so a
 * stranger who spends an address's numbers never leaves its owner with no way in. A browser not known to
 * the address is held as well to the key's own number of link requests an hour. Past any of them the
 * answer is `overLimit` with `Retry-After`, the same on file or not. The operation keeps its own
 * transactions, so each count is made, and read back, before the call is judged and outside any
 * transaction: calls sent together are each counted before any goes on. The asking is the flow's
 * ({@see SignInFlows::askLink()}), which the server's pages run too.
 *
 * While a challenge plugin is on, the call is sent with a passing answer to the challenge of signing in
 * (`readSignInChallenge`), and is refused `challengeNeeded` without one, with nothing asked; where the
 * answer cannot be judged it is refused `unavailable` (SEC-15).
 */
final readonly class RequestSignInLink
{
    /**
     * @param  SignInFlows  $flows  Asks for the link.
     * @param  FirstPartyLanding  $landing  The frontend's origin, which the link lands on.
     */
    public function __construct(
        private SignInFlows $flows,
        private FirstPartyLanding $landing,
    ) {}

    /**
     * Ask for it.
     *
     * @param  RequestSignInLinkRequest  $request  The address and the type of link.
     * @return null|Refusal|RefusalResponse No body; a refusal with code `overLimit` and `Retry-After`, past one of
     *                                      the numbers; `challengeNeeded` or `unavailable` for the challenge.
     */
    public function __invoke(RequestSignInLinkRequest $request): Refusal|RefusalResponse|null
    {
        $asked = $this->flows->askLink($request, $request->address(), $request->linkType(), $this->landing->of($request), $request->challengeAnswer());

        return $asked === true ? null : $asked;
    }
}
