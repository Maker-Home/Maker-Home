<?php

declare(strict_types=1);

namespace App\Services\AppData;

use App\Contracts\People\PersonReferenceHolder;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The references to people of what apps keep about them, for a merge (docs/design.md MEM-14, API-27): an
 * app keeps one object for a person, so for each app the kept person's object stays, and the merged
 * person's moves to the kept person only where they have none, and is removed otherwise, through the
 * audit path. Nothing refuses a merge.
 */
final readonly class AppDataReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  AppDataService  $appData  What apps keep, the one place it is read and written.
     */
    public function __construct(private AppDataService $appData) {}

    /**
     * Nothing of this stands in a merge's way.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move, or remove where the kept person has one for the same app, each object of the merged person.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        $this->appData->moveForMerge($merge->from, $merge->to);
    }
}
