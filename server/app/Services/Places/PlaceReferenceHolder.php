<?php

declare(strict_types=1);

namespace App\Services\Places;

use App\Contracts\People\PersonReferenceHolder;
use App\Services\Areas\Areas;
use App\Services\Tools\Tools;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The references of tools and areas to people, for a merge (docs/design.md MEM-14): an out-of-service
 * mark names who made it, which moves to the person kept. Nothing is removed, so a merge refuses nothing.
 */
final readonly class PlaceReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  Tools  $tools  Moves the tools' marks.
     * @param  Areas  $areas  Moves the areas' marks.
     */
    public function __construct(
        private Tools $tools,
        private Areas $areas,
    ) {}

    /**
     * Nothing of a tool or an area stands in a merge's way.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move the merged person's marks to the person kept.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        $this->tools->moveReferences($merge->from, $merge->to);
        $this->areas->moveReferences($merge->from, $merge->to);
    }
}
