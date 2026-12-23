<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Certifications;

use App\Http\Resources\Certifications\CertificationHolding;
use App\Models\Certifications\CertificationHolding as HoldingRecord;
use App\Services\Certifications\CertificationResources;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * Read a person's holding of a certification (CERT-6, CERT-7, CERT-9): who holds what, where
 * it stands today and the days of its latest period, its last grant and, once revoked, its revocation.
 */
final readonly class ReadCertificationHolding
{
    /** The answers of the certifications part. */
    public function __construct(private CertificationResources $resources) {}

    /** The holding. */
    public function __invoke(Request $request, HoldingRecord $certificationHoldingId): CertificationHolding
    {
        return $this->resources->holding($certificationHoldingId, Caller::of($request));
    }
}
