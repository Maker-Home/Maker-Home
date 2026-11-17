<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Certifications;

use App\Http\Requests\Certifications\RevokeCertificationHoldingRequest;
use App\Http\Resources\Certifications\CertificationHolding;
use App\Models\Certifications\CertificationHolding as HoldingRecord;
use App\Services\Certifications\CertificationAnswers;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\CertificationReferences;
use App\Support\Api\Caller;

/**
 * Revoke a person's certification (docs/design.md CERT-9): at once, with a reason, so it counts nowhere
 * from now on. An admin presses Revoke on a person's page or a holding's. The holding is kept with who
 * revoked it, when and why, and a later grant starts a new holding. An area's steward revokes the
 * certifications managed from their area alone, and an instructor for their own classes those their
 * course grants or refreshes. A holding revoked already is answered as it is.
 */
final readonly class RevokeCertificationHolding
{
    /**
     * @param  CertificationHoldings  $holdings  The holdings.
     * @param  CertificationReferences  $references  Who revokes it.
     * @param  CertificationAnswers  $answers  The answer.
     */
    public function __construct(
        private CertificationHoldings $holdings,
        private CertificationReferences $references,
        private CertificationAnswers $answers,
    ) {}

    /**
     * Revoke it.
     *
     * @param  RevokeCertificationHoldingRequest  $request  The reason.
     * @param  HoldingRecord  $certificationHoldingId  The holding the path named.
     */
    public function __invoke(RevokeCertificationHoldingRequest $request, HoldingRecord $certificationHoldingId): CertificationHolding
    {
        $caller = Caller::of($request);

        return $this->answers->holding($this->holdings->revoke($certificationHoldingId, $this->references->personOf($caller), $request->reason()), $caller);
    }
}
