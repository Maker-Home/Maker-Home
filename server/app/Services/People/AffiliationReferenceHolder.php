<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\People\PersonReferenceHolder;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The affiliations' references to people, for a merge (docs/design.md MEM-14, MEM-23): each affiliation names the
 * person who holds it, who recorded it and who ended it. Each is moved to the person kept, so the person
 * kept holds the merged person's affiliations. A merge refuses nothing and removes nothing.
 */
final readonly class AffiliationReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  Affiliations  $affiliations  Moves the affiliations.
     */
    public function __construct(private Affiliations $affiliations) {}

    /**
     * Nothing of the affiliations stands in a merge's way.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move the affiliations that name the merged person to the person kept.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        $this->affiliations->moveReferences($merge);
    }
}
