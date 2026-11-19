<?php

declare(strict_types=1);

namespace App\Services\EventListings;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\EventListings\EventListing;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The references of event listings to people, for a merge (docs/design.md MEM-14): a listing names who
 * marked it posted by hand, and that moves to the person kept.
 */
final readonly class EventListingReferenceHolder implements PersonReferenceHolder
{
    /**
     * A merge is never refused for a listing.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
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
        foreach (EventListing::PERSON_COLUMNS as $column) {
            foreach (EventListing::query()->where($column, $merge->from->id)->orderBy('id')->get() as $listing) {
                $listing->movePerson($column, $merge->from->id, $merge->to->id);
            }
        }
    }
}
