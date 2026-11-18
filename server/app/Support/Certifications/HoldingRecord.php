<?php

declare(strict_types=1);

namespace App\Support\Certifications;

use App\Models\Certifications\CertificationGrant;
use App\Models\Certifications\CertificationHolding;

/**
 * A holding of a certification with every grant made under it, oldest first: what is read to tell where
 * it stood at a moment that has passed (docs/design.md CERT-5, CERT-6). It is read when asked and never
 * stored (P6).
 */
final readonly class HoldingRecord
{
    /**
     * @param  CertificationHolding  $holding  The holding, its certification loaded.
     * @param  list<CertificationGrant>  $grants  Its grants, oldest first.
     */
    public function __construct(
        public CertificationHolding $holding,
        public array $grants,
    ) {}
}
