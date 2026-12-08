<?php

declare(strict_types=1);

namespace App\Services\Violations;

use App\Contracts\People\PersonReferenceHolder;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The violations as a holder of references to people (docs/design.md MEM-14): a merge moves each violation that
 * names the person merged away, as whose it is or who recorded, withdrew or reviewed it, to the person kept.
 */
final readonly class ViolationReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  Violations  $violations  Moves the violations.
     */
    public function __construct(private Violations $violations) {}

    /**
     * Nothing of the violations stands in a merge's way.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move the violations that name the merged person to the person kept.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        $this->violations->moveReferences($merge);
    }
}
