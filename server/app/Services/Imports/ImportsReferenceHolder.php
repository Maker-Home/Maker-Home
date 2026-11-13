<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\Imports\ImportLink;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The import's references to people, for a merge (docs/design.md MEM-14): the links from a source's
 * people and the runs that brought one person up to date. Both move to the person kept, so the person
 * merged in keeps coming up to date from the source as the person kept. Who started a run is named by
 * public id, as the trail names people, and stays as it was.
 *
 * Where both people were linked from one source, the person kept then has two links from it. The import
 * brings that person's details from the older link alone and counts the other record refused
 * ({@see PeopleImport}), so two runs never write the two records over each other.
 */
final readonly class ImportsReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  ImportRuns  $runs  Moves the runs, which are working state.
     */
    public function __construct(private ImportRuns $runs) {}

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
        $this->runs->movePerson($from, $to);
    }
}
