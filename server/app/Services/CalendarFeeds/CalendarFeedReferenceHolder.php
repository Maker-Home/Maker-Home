<?php

declare(strict_types=1);

namespace App\Services\CalendarFeeds;

use App\Contracts\People\PersonReferenceHolder;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The calendar feeds as a holder of references to people (docs/design.md MEM-14, API-23): a merge deletes
 * the feed of the person merged, so its secret address stops, and the person kept keeps their own.
 */
final readonly class CalendarFeedReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  CalendarFeeds  $feeds  Deletes the feed.
     */
    public function __construct(private CalendarFeeds $feeds) {}

    /**
     * Nothing of the feeds stands in a merge's way.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Delete the merged person's feed.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        $this->feeds->removeOf($merge->from);
    }
}
