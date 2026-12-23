<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Certifications;

use App\Http\Requests\Certifications\ReadCertificationRequest;
use App\Http\Resources\Certifications\Certification;
use App\Models\Certifications\Certification as CertificationRecord;
use App\Services\Certifications\CertificationResources;
use App\Services\Includes\IncludeReader;
use App\Support\Api\Caller;

/**
 * Read a certification (CERT-1, CERT-2, CERT-5, CERT-6, CERT-7, CERT-11): its figures, its programs,
 * the area it belongs to, and the tools, areas and programs that require it, those the caller may see; and,
 * to a caller who reads or manages every program, the programs whose instructors hold it.
 *
 * A caller names in `include` what to give beside it (API-25): who holds it, the first page of the list of
 * holdings kept to it, which listCertificationHoldings goes on from. The answer then carries `included`,
 * `includable` and `includeWaiting`. An include the caller may not be given is left out, and the call is
 * never refused for it.
 */
final readonly class ReadCertification
{
    /** The answer, and the reader of the includes named. */
    public function __construct(private CertificationResources $resources, private IncludeReader $includes) {}

    /** The certification, with the includes named. */
    public function __invoke(ReadCertificationRequest $request, CertificationRecord $certificationId): Certification
    {
        $caller = Caller::of($request);
        $certification = $this->resources->certification($certificationId, $caller, true);

        return $request->sentInclude() ? $certification->withIncluded($this->includes->read($caller, $certificationId, $certificationId->publicId(), $request->includes())) : $certification;
    }
}
