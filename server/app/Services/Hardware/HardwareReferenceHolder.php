<?php

declare(strict_types=1);

namespace App\Services\Hardware;

use App\Contracts\People\PersonReferenceHolder;
use App\Services\HardwareReleases\HardwareReleases;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The hardware's references to people, for a merge (docs/design.md MEM-14): each piece names who added
 * it, who pointed it at an event and who ordered its release, and each release who uploaded it (HW-15),
 * and each moves to the person kept. Nothing is removed, so a merge refuses nothing and removes nothing.
 */
final readonly class HardwareReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  HardwareService  $hardware  Moves the pieces' references.
     * @param  HardwareReleases  $releases  Moves the releases'.
     */
    public function __construct(
        private HardwareService $hardware,
        private HardwareReleases $releases,
    ) {}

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
        $this->releases->moveReferences($merge);
    }
}
