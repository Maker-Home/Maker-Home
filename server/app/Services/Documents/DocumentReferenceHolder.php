<?php

declare(strict_types=1);

namespace App\Services\Documents;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\Documents\DocumentVersion;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The documents part's references to people, for a merge (docs/design.md MEM-14): each version of a document names
 * the person who made it, and that moves to the person kept. A version is never removed, so a merge
 * refuses nothing and removes nothing.
 */
final readonly class DocumentReferenceHolder implements PersonReferenceHolder
{
    /**
     * Nothing of documents stands in a merge's way.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move the person who made each version to the person kept.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        foreach (DocumentVersion::query()->where('made_by_person_id', $merge->from->id)->orderBy('id')->get() as $version) {
            $version->moveMaker($merge->to->id);
        }
    }
}
