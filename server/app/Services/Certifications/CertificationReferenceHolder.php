<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use App\Contracts\People\PersonReferenceHolder;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The certifications' references to people, for a merge (docs/design.md MEM-14, CERT-6): a holding names
 * its holder and who revoked it, and a grant who granted it. Each moves to the person kept. Where both
 * people hold one certification, the holding that counts longer stays and the other is revoked, so the
 * person kept holds one. A merge refuses nothing and removes nothing.
 */
final readonly class CertificationReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  CertificationHoldings  $holdings  Moves the holdings and grants.
     */
    public function __construct(private CertificationHoldings $holdings) {}

    /**
     * Nothing of the certifications stands in a merge's way.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move the merged person's holdings and the grants and revocations they made to the person kept.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        $this->holdings->moveReferences($merge);
    }
}
