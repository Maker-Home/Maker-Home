<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Http\Requests\Registrations\SignSignatureRequestAgreementRequest;
use App\Http\Resources\Registrations\SignatureRequest as SignatureRequestAnswer;
use App\Models\Registrations\SignatureRequest;
use App\Services\Registrations\SignatureRequestAnswers;
use App\Services\Registrations\SignatureRequests;
use App\Support\Api\AddressFacts;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Sign the waiver through a signature request (docs/design.md AGR-2, AGR-6): the page the code opens on
 * the person's own phone calls it once they have read the waiver and typed their name. The signature is
 * the person's own, recorded as signed at the check-in and naming the request, and is announced as any
 * is, so the person waiting is checked in. The name is taken as typed: for a person under 18 it is a
 * parent's or guardian's, recorded with no guardian on record named, and it counts while they are under 18.
 *
 * Anyone may call it with the code's secret, and a caller whose token the emailed link was exchanged for
 * may call it for that one request with no secret; any other request is answered to that token as one that
 * does not exist, counted as nothing (SEC-32). It keeps an idempotency key.
 */
final readonly class SignSignatureRequestAgreement
{
    /**
     * @param  SignatureRequests  $requests  The secret's check, the link's, and the signing.
     * @param  SignatureRequestAnswers  $answers  The answer.
     */
    public function __construct(
        private SignatureRequests $requests,
        private SignatureRequestAnswers $answers,
    ) {}

    /**
     * Sign it.
     *
     * @param  SignSignatureRequestAgreementRequest  $request  The secret, the agreement and version, and the name.
     * @param  SignatureRequest  $signatureRequestId  The request the path names.
     * @return SignatureRequestAnswer|Refusal A refusal: `notFound` for a wrong secret, or none sent by a
     *                                        caller who holds no link's token for the request; `overLimit` past the
     *                                        address's number of refused credentials;
     *                                        `signatureRequestRefused` for a request not open;
     *                                        `unknownReference`; `versionNotCurrent`.
     */
    public function __invoke(SignSignatureRequestAgreementRequest $request, SignatureRequest $signatureRequestId): SignatureRequestAnswer|Refusal
    {
        $secret = $request->secret();
        $proven = $secret === null
            ? ($this->requests->provenByLink(Caller::of($request), $signatureRequestId) ?? StandardRefusals::notFound())
            : $this->requests->proven($signatureRequestId, $secret, AddressFacts::of($request)->callerAddress());
        if ($proven instanceof Refusal) {
            return $proven;
        }
        $signed = $this->requests->sign($signatureRequestId, $request->agreementKey(), $request->versionNumber(), $request->nameAsSigned());

        return $signed instanceof Refusal ? $signed : $this->answers->one($signed);
    }
}
