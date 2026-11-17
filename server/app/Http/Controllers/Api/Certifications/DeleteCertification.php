<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Certifications;

use App\Http\Resources\Certifications\Certification;
use App\Models\Certifications\Certification as CertificationRecord;
use App\Services\Certifications\CertificationAnswers;
use App\Services\Certifications\Certifications;

/**
 * Delete a certification (docs/design.md CERT-1): it is granted to nobody from now on and takes no change,
 * and it is kept, read and listed, with every holding of it, since they name it. An admin presses Delete on
 * a certification's page. One deleted already is answered as it is.
 */
final readonly class DeleteCertification
{
    /**
     * @param  Certifications  $certifications  The certifications.
     * @param  CertificationAnswers  $answers  The answer.
     */
    public function __construct(
        private Certifications $certifications,
        private CertificationAnswers $answers,
    ) {}

    /**
     * Delete it.
     *
     * @param  CertificationRecord  $certificationId  The certification the path named.
     */
    public function __invoke(CertificationRecord $certificationId): Certification
    {
        return $this->answers->certification($this->certifications->delete($certificationId));
    }
}
