<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Certifications;

use App\Http\Resources\Certifications\CertificationHolding;
use App\Models\Certifications\CertificationHolding as HoldingRecord;
use App\Services\Certifications\CertificationResources;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * Read a person's holding of a certification (docs/design.md CERT-6, CERT-7, CERT-9, CERT-10): who holds
 * what, where it stands today and the days of its latest period, its last grant and, once revoked, its
 * revocation. A holding's page reads it when it opens, and the portal when a member opens one of theirs.
 */
final readonly class ReadCertificationHolding
{
    /**
     * @param  CertificationResources  $resources  The answer.
     */
    public function __construct(private CertificationResources $resources) {}

    /**
     * The holding.
     *
     * @param  Request  $request  The call, which carries the caller.
     * @param  HoldingRecord  $certificationHoldingId  The holding the path named.
     */
    public function __invoke(Request $request, HoldingRecord $certificationHoldingId): CertificationHolding
    {
        return $this->resources->holding($certificationHoldingId, Caller::of($request));
    }
}
