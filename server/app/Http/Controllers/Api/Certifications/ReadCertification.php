<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Certifications;

use App\Http\Resources\Certifications\Certification;
use App\Models\Certifications\Certification as CertificationRecord;
use App\Services\Certifications\CertificationResources;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * Read a certification (docs/design.md CERT-1, CERT-2, CERT-5, CERT-6, CERT-7, CERT-11): its figures, its
 * courses, the area it belongs to, and the tools, areas and courses that require it, those the caller
 * may see; and, to a caller who reads or manages every course, the courses whose instructors hold it. A
 * certification's page reads it when it opens.
 */
final readonly class ReadCertification
{
    /**
     * @param  CertificationResources  $resources  The answer.
     */
    public function __construct(private CertificationResources $resources) {}

    /**
     * The certification.
     *
     * @param  Request  $request  The call, which carries the caller.
     * @param  CertificationRecord  $certificationId  The certification the path named.
     */
    public function __invoke(Request $request, CertificationRecord $certificationId): Certification
    {
        return $this->resources->certification($certificationId, Caller::of($request), true);
    }
}
