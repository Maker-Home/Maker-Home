<?php

declare(strict_types=1);

namespace App\Services\Hardware;

use App\Contracts\People\PersonReferenceHolder;
use App\Services\HardwareReleases\HardwareReleases;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The hardware's references to people, for a merge (MEM-14): who added a piece, who pointed it at a session,
 * who ordered its release and who uploaded each release (HW-15) each move to the person kept, and nothing
 * stands in a merge's way.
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

    /** Nothing of the hardware stands in a merge's way: never a refusal. */
    #[\Override]
    public function checkMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /** Move the merged person's references to the person kept. */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        $this->hardware->moveReferences($merge->from, $merge->to);
        $this->releases->moveReferences($merge);
    }
}
