<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Certifications;

use App\Http\Requests\Certifications\RevokeCertificationHoldingRequest;
use App\Http\Resources\Certifications\CertificationHolding;
use App\Models\Certifications\CertificationHolding as HoldingRecord;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\CertificationResources;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Revoke a person's certification (docs/design.md CERT-9): at once, with a reason, so it counts nowhere
 * from now on. An admin presses Revoke on a person's page or a holding's. The holding is kept with who
 * revoked it, when and why, and a later grant starts a new holding. An area's steward revokes the
 * certifications of their area alone, and an instructor for their own classes those their
 * program grants or refreshes. A holding revoked already is answered as it is.
 */
final readonly class RevokeCertificationHolding
{
    /**
     * @param  CertificationHoldings  $holdings  The holdings.
     * @param  ActedByCaller  $actors  Who revokes it: the caller's person, or an integration key.
     * @param  CertificationResources  $resources  The answer.
     * @param  KeyColumns  $keyColumns  Whether the holding keeps the key yet.
     */
    public function __construct(
        private CertificationHoldings $holdings,
        private ActedByCaller $actors,
        private CertificationResources $resources,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Revoke it.
     *
     * @param  RevokeCertificationHoldingRequest  $request  The reason.
     * @param  HoldingRecord  $certificationHoldingId  The holding the path named.
     * @return CertificationHolding|Refusal A refusal: `unavailable` for a key while the update that keeps it has not run.
     */
    public function __invoke(RevokeCertificationHoldingRequest $request, HoldingRecord $certificationHoldingId): CertificationHolding|Refusal
    {
        $caller = Caller::of($request);
        $by = $this->actors->of($caller);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'revoke certifications', ['certification_holdings.revoked_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }

        return $this->resources->holding($this->holdings->revoke($certificationHoldingId, $by, $request->reason()), $caller);
    }
}
