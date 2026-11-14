<?php

declare(strict_types=1);

namespace App\Services\Pages;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\Pages\PageVersion;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The pages part's references to people, for a merge (docs/design.md MEM-14): each version of a page names
 * the person who made it, and that moves to the person kept. A version is never removed, so a merge
 * refuses nothing and removes nothing.
 */
final readonly class PageReferenceHolder implements PersonReferenceHolder
{
    /**
     * Nothing of pages stands in a merge's way.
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
        foreach (PageVersion::query()->where('made_by_person_id', $merge->from->id)->orderBy('id')->get() as $version) {
            $version->moveMaker($merge->to->id);
        }
    }
}
