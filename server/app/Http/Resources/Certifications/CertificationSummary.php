<?php

declare(strict_types=1);

namespace App\Http\Resources\Certifications;

use App\Models\Certifications\Certification as CertificationRecord;
use App\Support\PublicId;

/**
 * A certification named in another record's answer (docs/design.md CERT-1), as the certification a
 * holding is of: its id and its name together.
 */
final readonly class CertificationSummary
{
    /**
     * @param  PublicId  $id  The certification's id.
     * @param  string  $name  Its name.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
    ) {}

    /**
     * The summary of a certification.
     *
     * @param  CertificationRecord  $certification  The certification, saved.
     */
    public static function of(CertificationRecord $certification): self
    {
        return new self($certification->publicId(), $certification->name);
    }
}
