<?php

declare(strict_types=1);

namespace App\Jobs\EventListings;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\EventListings\EventListingRun;
use App\Support\EventListings\ListingNotPostedYet;

/**
 * Sends what one listing of an event needs to its place (docs/design.md EVT-13, EVT-38, INT-7, P8):
 * pushed by the events' listeners for each listing of a run published, changed or canceled. What is due is
 * worked out when it runs, so a job run twice, or after a later one, sends nothing twice. A place that
 * cannot take it now makes the job try again.
 */
final class PostEventListing extends QueuedJob
{
    /**
     * @param  string  $listingId  The listing's public id.
     */
    public function __construct(
        public readonly string $listingId,
    ) {}

    /**
     * Send it.
     *
     * @param  EventListingRun  $run  Sends what is due.
     *
     * @throws ListingNotPostedYet When it could not be sent now: the job is tried again.
     */
    public function handle(EventListingRun $run): void
    {
        $run->work($this->listingId);
    }
}
