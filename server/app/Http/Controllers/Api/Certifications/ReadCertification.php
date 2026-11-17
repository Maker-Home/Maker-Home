<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Certifications;

use App\Http\Resources\Certifications\Certification;
use App\Models\Certifications\Certification as CertificationRecord;
use App\Services\Certifications\CertificationAnswers;

/**
 * Read a certification (docs/design.md CERT-1, CERT-6, CERT-7): its figures, its courses and the area it
 * is managed from. A certification's page reads it when it opens.
 */
final readonly class ReadCertification
{
    /**
     * @param  CertificationAnswers  $answers  The answer.
     */
    public function __construct(private CertificationAnswers $answers) {}

    /**
     * The certification.
     *
     * @param  CertificationRecord  $certificationId  The certification the path named.
     */
    public function __invoke(CertificationRecord $certificationId): Certification
    {
        return $this->answers->certification($certificationId);
    }
}
