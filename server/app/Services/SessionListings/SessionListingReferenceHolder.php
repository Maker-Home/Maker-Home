<?php

declare(strict_types=1);

namespace App\Services\SessionListings;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\SessionListings\SessionListing;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The references of session listings to people, for a merge (docs/design.md MEM-14): a listing names who
 * marked it posted by hand, and that moves to the person kept.
 */
final readonly class SessionListingReferenceHolder implements PersonReferenceHolder
{
    /**
     * A merge is never refused for a listing.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function checkMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move each column that names the person merged.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        foreach (SessionListing::PERSON_COLUMNS as $column) {
            foreach (SessionListing::query()->where($column, $merge->from->id)->orderBy('id')->get() as $listing) {
                $listing->movePerson($column, $merge->from->id, $merge->to->id);
            }
        }
    }
}
