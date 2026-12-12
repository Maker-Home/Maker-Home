<?php

declare(strict_types=1);

namespace App\Support\EventListings;

use App\Enums\EventListings\EventListingDue;
use App\Enums\EventListings\EventListingStatus;
use App\Models\EventListings\EventListing;

/**
 * One listing as it stands now (docs/design.md EVT-13, EVT-38, P6): its row, its destination, its run, what it
 * says now, what is due and its status, worked out together and never stored.
 */
final readonly class EventListingView
{
    /**
     * @param  EventListing  $listing  The row.
     * @param  ?EventListingDestination  $destination  Its destination; null where the plugin's folder is gone or it no longer posts.
     * @param  ListingRun  $run  The event's run.
     * @param  ?PreparedListing  $prepared  What it says now; null while the frontend's address is not set.
     * @param  ?string  $digest  The digest of what its destination would show now: of the listing for a publisher, of its post's own values for a transport; null where it cannot be said.
     * @param  ?EventListingDue  $due  What is due; null for nothing.
     * @param  EventListingStatus  $status  Where it stands.
     */
    public function __construct(
        public EventListing $listing,
        public ?EventListingDestination $destination,
        public ListingRun $run,
        public ?PreparedListing $prepared,
        public ?string $digest,
        public ?EventListingDue $due,
        public EventListingStatus $status,
    ) {}

    /**
     * Whether it waits for a person to post it by hand.
     */
    public function waits(): bool
    {
        return $this->status === EventListingStatus::Waiting;
    }
}
