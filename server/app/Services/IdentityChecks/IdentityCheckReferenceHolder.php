<?php

declare(strict_types=1);

namespace App\Services\IdentityChecks;

use App\Contracts\People\PersonReferenceHolder;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The identity checks' references to people, for a merge (docs/design.md MEM-14, MEM-18): each check
 * names the person whose document it was and the person who checked it. Both are moved to the person
 * kept, so the person kept is shown as checked. A merge refuses nothing and removes nothing.
 */
final readonly class IdentityCheckReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  IdentityChecks  $checks  Moves the checks.
     */
    public function __construct(private IdentityChecks $checks) {}

    /**
     * Nothing of the checks stands in a merge's way.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move the checks that name the merged person to the person kept.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        $this->checks->moveReferences($merge);
    }
}
