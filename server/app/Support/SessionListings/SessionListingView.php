<?php

declare(strict_types=1);

namespace App\Support\SessionListings;

use App\Enums\SessionListings\SessionListingDue;
use App\Enums\SessionListings\SessionListingStatus;
use App\Models\SessionListings\SessionListing;

/**
 * One listing as it stands now (docs/design.md EVT-13, EVT-38, P6): its row, its destination, its run, what it
 * says now, what is due and its status, worked out together and never stored.
 */
final readonly class SessionListingView
{
    /**
     * @param  SessionListing  $listing  The row.
     * @param  ?SessionListingDestination  $destination  Its destination; null where the plugin's folder is gone or it no longer posts.
     * @param  ListingRun  $run  The session's run.
     * @param  ?PreparedListing  $prepared  What it says now; null while no first-party frontend is registered.
     * @param  ?string  $digest  The digest of what its destination would show now: of the listing for a publisher, of its post's own values for a transport; null where it cannot be said.
     * @param  ?SessionListingDue  $due  What is due; null for nothing.
     * @param  SessionListingStatus  $status  Where it stands.
     */
    public function __construct(
        public SessionListing $listing,
        public ?SessionListingDestination $destination,
        public ListingRun $run,
        public ?PreparedListing $prepared,
        public ?string $digest,
        public ?SessionListingDue $due,
        public SessionListingStatus $status,
    ) {}

    /**
     * Whether it waits for a person to post it by hand.
     */
    public function waits(): bool
    {
        return $this->status === SessionListingStatus::Waiting;
    }
}
