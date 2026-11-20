<?php

declare(strict_types=1);

namespace App\Services\Hardware;

use App\Contracts\People\PersonReferenceHolder;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The hardware's references to people, for a merge (docs/design.md MEM-14): each piece names who added
 * it, who started its latest set-up and who pointed it at an event, and each moves to the person kept. A piece is never removed, so a
 * merge refuses nothing and removes nothing.
 */
final readonly class HardwareReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  HardwareService  $hardware  Moves the references.
     */
    public function __construct(private HardwareService $hardware) {}

    /**
     * Nothing of the hardware stands in a merge's way.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move the merged person's references to the person kept.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        $this->hardware->moveReferences($merge->from, $merge->to);
    }
}
