<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendClaims;

use App\Http\Requests\FrontendClaims\RequestClaimLinkRequest;
use App\Services\SignInPages\SignInFlows;
use App\Support\Api\RefusalResponse;
use App\Support\Refusal;

/**
 * Ask, from the claim's link a browser opened on a first-party frontend, for a claim's link to an address
 * of the person's own, when the address that link was sent to cannot be theirs (docs/design.md MIG-4,
 * W-72, SEC-16). The answer is 202 with no body, at once and the same for every address: whether a link
 * goes is decided by a worker, and none goes to an address another person signs in with. The new link
 * goes to the address given and sets up the sign-in with it. Past a link's numbers for the address the
 * answer is `overLimit` with `Retry-After`. A browser in which no claim's link works is answered
 * `linkNotWorking`. The asking is the flow's ({@see SignInFlows::askClaimLink()}), which the server's
 * pages run too.
 */
final readonly class RequestClaimLink
{
    /**
     * @param  SignInFlows  $flows  Asks for the link.
     */
    public function __construct(private SignInFlows $flows) {}

    /**
     * Ask for it.
     *
     * @param  RequestClaimLinkRequest  $request  The address.
     * @return null|Refusal|RefusalResponse No body; a refusal with code `linkNotWorking`, or `overLimit`
     *                                      with `Retry-After`.
     */
    public function __invoke(RequestClaimLinkRequest $request): Refusal|RefusalResponse|null
    {
        $asked = $this->flows->askClaimLink($request, $request->address());

        return $asked === true ? null : $asked;
    }
}
