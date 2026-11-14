<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\SignIn\SinglePurposeLink;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The single-purpose links' references to people, for a merge (docs/design.md MEM-14): each link sent to
 * the person merged is moved to the person kept, through the audit path, so it still goes to whoever it
 * was sent to. The sessions its exchanges made are the sign-in part's, and move with every other session.
 */
final readonly class LinkReferenceHolder implements PersonReferenceHolder
{
    /**
     * Nothing here stands in the way of a merge.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move the merged person's links to the person kept.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        foreach (SinglePurposeLink::query()->where('person_id', $merge->from->id)->orderBy('id')->lockForUpdate()->get() as $link) {
            $link->person_id = $merge->to->id;
            $link->save();
        }
    }
}
