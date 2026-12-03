<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\People\PersonReferenceHolder;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The proofs' references to people, for a merge (docs/design.md MEM-14, MEM-23): each proof names the
 * person who showed it, who recorded it and who ended it. Each is moved to the person kept, so the person
 * kept holds the merged person's proofs. A merge refuses nothing and removes nothing.
 */
final readonly class ProofReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  Proofs  $proofs  Moves the proofs.
     */
    public function __construct(private Proofs $proofs) {}

    /**
     * Nothing of the proofs stands in a merge's way.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move the proofs that name the merged person to the person kept.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        $this->proofs->moveReferences($merge);
    }
}
