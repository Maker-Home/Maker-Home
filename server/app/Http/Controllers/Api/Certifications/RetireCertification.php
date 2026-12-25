<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Certifications;

use App\Http\Resources\Certifications\Certification;
use App\Models\Certifications\Certification as CertificationRecord;
use App\Services\Certifications\CertificationResources;
use App\Services\Certifications\Certifications;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Retire a certification (CERT-1): it is granted to nobody from now on and takes no change, and it is
 * kept, read and listed, with every holding of it, since they name it. One retired already is answered as
 * it is. One a tool or an area requires, or one an item includes units with, is refused.
 */
final readonly class RetireCertification
{
    /** The certifications and their answers. */
    public function __construct(
        private Certifications $certifications,
        private CertificationResources $resources,
    ) {}

    /**
     * Delete it.
     *
     * @return Certification|Refusal A refusal with code `certificationInUse` while a tool or an area requires it, or an item includes units with it.
     */
    public function __invoke(Request $request, CertificationRecord $certificationId): Certification|Refusal
    {
        $deleted = $this->certifications->delete($certificationId);

        return $deleted instanceof Refusal ? $deleted : $this->resources->certification($deleted, Caller::of($request));
    }
}
