<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SignIn;

use App\Contracts\SignIn\FreshProofs;
use App\Http\Requests\SignIn\RequestFreshProofRequest;
use App\Http\Resources\SignIn\FreshProofRequest;
use App\Support\Refusal;
use App\Support\SignIn\CurrentAccessToken;

/**
 * Ask for a fresh proof for one operation (docs/design.md SEC-59, API-13, API-15): the client names the
 * operation and the record, and is answered with the page on the sign-in pages to send the person to.
 * The proof is recorded on the sign-in session of the token in use. Only a token that can give a proof
 * reaches this: the scope step refuses a personal token.
 *
 * The page says what is about to be done in the server's own words, the operation's summary and the
 * records named, and the client has no say in them. A proof asked for an operation that asks each time
 * counts for one call of it, on exactly those records, once; one asked for an operation that asks for a
 * recent proof counts for every such operation for as long as a setting allows.
 */
final readonly class RequestFreshProof
{
    /**
     * @param  FreshProofs  $proofs  The proofs.
     */
    public function __construct(private FreshProofs $proofs) {}

    /**
     * Ask for it.
     *
     * @param  RequestFreshProofRequest  $request  The operation, its path parameters, the return address and the state.
     * @return FreshProofRequest|Refusal A refusal with code `noProofAsked`, `returnAddressRefused` or `malformed`.
     *
     * @throws \LogicException When no token came, which the permission step never lets through.
     */
    public function __invoke(RequestFreshProofRequest $request): FreshProofRequest|Refusal
    {
        $token = CurrentAccessToken::of($request) ?? throw new \LogicException('members.signIn.own is for a person: the permission step refuses a call without a token.');
        $proof = $this->proofs->request($token, $request->operationId(), $request->pathParameters(), $request->returnAddress(), $request->state());
        if ($proof instanceof Refusal) {
            return $proof;
        }

        return new FreshProofRequest($proof->publicId(), $this->proofs->proofAddress($proof), $proof->expires_at);
    }
}
