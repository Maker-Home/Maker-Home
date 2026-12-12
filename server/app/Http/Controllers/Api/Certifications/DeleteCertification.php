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
 * Delete a certification (docs/design.md CERT-1): it is granted to nobody from now on and takes no change,
 * and it is kept, read and listed, with every holding of it, since they name it. An admin presses Delete on
 * a certification's page. One deleted already is answered as it is. One a tool or an area still requires,
 * or one an item still includes units with, is refused.
 */
final readonly class DeleteCertification
{
    /**
     * @param  Certifications  $certifications  The certifications.
     * @param  CertificationResources  $resources  The answer.
     */
    public function __construct(
        private Certifications $certifications,
        private CertificationResources $resources,
    ) {}

    /**
     * Delete it.
     *
     * @param  Request  $request  The call, which carries the caller.
     * @param  CertificationRecord  $certificationId  The certification the path named.
     * @return Certification|Refusal A refusal with code `certificationInUse` while a tool or an area requires it, or an item includes units with it.
     */
    public function __invoke(Request $request, CertificationRecord $certificationId): Certification|Refusal
    {
        $deleted = $this->certifications->delete($certificationId);

        return $deleted instanceof Refusal ? $deleted : $this->resources->certification($deleted, Caller::of($request));
    }
}
