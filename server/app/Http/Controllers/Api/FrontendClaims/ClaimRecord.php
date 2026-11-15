<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendClaims;

use App\Http\Requests\FrontendClaims\ClaimRecordRequest;
use App\Http\Resources\FrontendSignIn\FrontendSignIn;
use App\Services\SignInPages\SignInFlows;
use App\Support\Refusal;
use App\Support\SignInPages\SignInOutcome;

/**
 * Claim the record of the claim's link a browser opened on a first-party frontend, with a first password
 * (docs/design.md MIG-4, W-72, SEC-20, NTF-9). Claiming uses the link up, sets the password, signs the
 * browser in and makes the address the link was sent to the person's sign-in address, in one
 * transaction, and is answered `signedIn`. A password the account does not take is `malformed` naming
 * `password`, with nothing changed. Where the link's address cannot be the person's sign-in address, the
 * answer is `claimNeedsOwnAddress`, with nothing changed, the link left working and nothing said of why:
 * the person gives an address of their own with `requestClaimLink`. A second press moments later is
 * answered as the first. A browser in which no claim's link works is answered `linkNotWorking`. The
 * operation keeps its own transactions, as the flow opens the press's. The claim is the flow's
 * ({@see SignInFlows::claim()}), which the server's pages run too.
 */
final readonly class ClaimRecord
{
    /**
     * @param  SignInFlows  $flows  Claims the record.
     */
    public function __construct(private SignInFlows $flows) {}

    /**
     * Claim it.
     *
     * @param  ClaimRecordRequest  $request  The first password.
     * @return FrontendSignIn|Refusal A refusal with code `malformed` naming `password`, `claimNeedsOwnAddress`
     *                                or `linkNotWorking`.
     */
    public function __invoke(ClaimRecordRequest $request): FrontendSignIn|Refusal
    {
        $outcome = $this->flows->claim($request, $request->password());

        return $outcome instanceof SignInOutcome ? FrontendSignIn::of($outcome) : $outcome;
    }
}
