<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Http\Requests\Registrations\SignSignatureRequestAgreementRequest;
use App\Http\Resources\Registrations\SignatureRequest as SignatureRequestResource;
use App\Models\Registrations\SignatureRequest;
use App\Services\Registrations\SignatureRequestResources;
use App\Services\Registrations\SignatureRequests;
use App\Support\Api\AddressDetails;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Sign an agreement through a signature request (docs/design.md AGR-2, AGR-6, AGR-8, MEM-22): the page the
 * code opens on the person's own phone calls it once they have read the agreement and typed their name. The
 * signature is one part, recorded as signed at the check-in, or at onboarding for a request made for a
 * person, and naming the request, and is announced as any is, so the person waiting is checked in once
 * they are current. An adult signs their own part. A person under 18 signs their own, and a parent or
 * guardian theirs, each by its own call on the same request, in either order: the guardian's in the name
 * typed, recorded with no guardian on record named, counting while the person is under 18. The request
 * stays open until both are signed.
 *
 * Anyone may call it with the code's secret, and a caller whose token the emailed link was exchanged for
 * may call it for that one request with no secret; any other request is answered to that token as one that
 * does not exist, which is not written as a refused credential and is counted once, as a failure of the
 * class by the rate limit step (SEC-32). It keeps an idempotency key.
 */
final readonly class SignSignatureRequestAgreement
{
    /**
     * @param  SignatureRequests  $requests  The secret's check, the link's, and the signing.
     * @param  SignatureRequestResources  $resources  The answer.
     */
    public function __construct(
        private SignatureRequests $requests,
        private SignatureRequestResources $resources,
    ) {}

    /**
     * Sign it.
     *
     * @param  SignSignatureRequestAgreementRequest  $request  The secret, the agreement and version, and the name.
     * @param  SignatureRequest  $signatureRequestId  The request the path names.
     * @return SignatureRequestResource|Refusal A refusal: `notFound` for a wrong secret, or none sent by a
     *                                          caller who holds no link's token for the request;
     *                                          `signatureRequestRefused` for a request not open;
     *                                          `unknownReference`; `signerNeeded` for a person under 18
     *                                          with no part said; `notUnder18` for a guardian's part of an
     *                                          adult; `alreadySigned` for a part that counts already;
     *                                          `versionNotCurrent`; `audienceExcludes` naming the set for
     *                                          a person the agreement is not for.
     */
    public function __invoke(SignSignatureRequestAgreementRequest $request, SignatureRequest $signatureRequestId): SignatureRequestResource|Refusal
    {
        $secret = $request->secret();
        $proven = $secret === null
            ? ($this->requests->provenByLink(Caller::of($request), $signatureRequestId) ?? StandardRefusals::notFound())
            : $this->requests->proven($signatureRequestId, $secret, AddressDetails::of($request)->callerAddress());
        if ($proven instanceof Refusal) {
            return $proven;
        }
        $signed = $this->requests->sign($signatureRequestId, $request->documentId(), $request->versionNumber(), $request->nameAsSigned(), $request->signer());

        return $signed instanceof Refusal ? $signed : $this->resources->one($signed);
    }
}
