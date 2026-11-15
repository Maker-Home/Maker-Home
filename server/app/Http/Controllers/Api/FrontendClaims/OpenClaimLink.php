<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendClaims;

use App\Enums\SignInPages\LinkKind;
use App\Http\Requests\FrontendClaims\OpenClaimLinkRequest;
use App\Http\Resources\FrontendClaims\OpenedClaimLink;
use App\Services\SignInPages\SignInFlows;
use App\Support\Refusal;
use App\Support\SignInPages\ClaimLinkFacts;
use App\Support\SignInPages\LinkOpened;

/**
 * Open a claim's link on a first-party frontend (docs/design.md MIG-4, W-72, SEC-32, R191): the frontend
 * passes on the secret the link's address carried, and draws its page from the answer, under an address
 * that carries none. Opening never acts. A link that still works is kept in the browser's session, for a
 * press in the same browser, and the answer says nothing of the record, only what the first password
 * must be. A link that was never given, has been used, has run out, is of another kind, or names a
 * person who may no longer sign in or signs in already is answered `linkNotWorking`, the same for each.
 * Opening is the flow's ({@see SignInFlows::openLink()}), which the server's pages run too.
 */
final readonly class OpenClaimLink
{
    /**
     * @param  SignInFlows  $flows  Opens the link, and says what it says.
     */
    public function __construct(private SignInFlows $flows) {}

    /**
     * Open it.
     *
     * @param  OpenClaimLinkRequest  $request  The link's secret.
     * @return OpenedClaimLink|Refusal A refusal with code `linkNotWorking`.
     */
    public function __invoke(OpenClaimLinkRequest $request): OpenedClaimLink|Refusal
    {
        $opened = $this->flows->openLink($request, $request->secret(), LinkKind::Claim);
        if (! $opened instanceof LinkOpened) {
            return $opened;
        }
        $facts = $this->flows->openedClaim($request);

        return $facts instanceof ClaimLinkFacts ? OpenedClaimLink::of($facts) : $facts;
    }
}
