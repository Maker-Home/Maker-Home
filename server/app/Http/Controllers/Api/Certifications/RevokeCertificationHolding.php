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
 * Revoke a person's certification (CERT-9): at once, with a reason, so it counts nowhere from now on.
 *
 * The holding is kept with who revoked it, when and why, and a later grant starts a new holding. A caller
 * limited to some areas revokes the certifications of those areas alone, and one limited to a program those
 * the program grants or refreshes. A holding revoked already is answered as it is.
 */
final readonly class RevokeCertificationHolding
{
    /**
     * @param  ActedByCaller  $actors  Who revokes it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether the database keeps the key that revokes.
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
     * @return CertificationHolding|Refusal A refusal with code `unavailable` for a key while the database change that keeps it is pending.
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
