<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\Imports\ImportLink;
use App\Models\Imports\ImportRun;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The import's references to people, for a merge (docs/design.md MEM-14): the links from a source's
 * people and the runs that brought one person up to date. Both move to the person kept, so the person
 * merged in keeps coming up to date from the source as the person kept. Who started a run is named by
 * public id, as the trail names people, and stays as it was.
 */
final readonly class ImportsReferenceHolder implements PersonReferenceHolder
{
    /**
     * Nothing here stops a merge.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move every reference to the person merged.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        [$from, $to] = [$merge->from->id, $merge->to->id];
        foreach (ImportLink::query()->where('person_id', $from)->orderBy('id')->get() as $link) {
            $link->person_id = $to;
            $link->save();
        }
        foreach (ImportRun::query()->where('person_id', $from)->orderBy('id')->get() as $run) {
            $run->person_id = $to;
            $run->save();
        }
    }
}
