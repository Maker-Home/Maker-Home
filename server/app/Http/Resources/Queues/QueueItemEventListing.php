<?php

declare(strict_types=1);

namespace App\Http\Resources\Queues;

use App\Enums\EventListings\EventListingDue;
use App\Http\Resources\EventListings\EventPublisherSummary;
use App\Support\PublicId;
use App\Support\Queues\EventListingFacts;

/**
 * What a listing to post by hand is, as the API gives it on an item of the queue of listings to post
 * (docs/design.md EVT-38): its event, its place and what is due there.
 */
final readonly class QueueItemEventListing
{
    /**
     * @param  PublicId  $eventId  The event's id, the first of its run for a run of repeats.
     * @param  string  $eventTitle  What the event is called.
     * @param  EventPublisherSummary  $publisher  The place it is posted to.
     * @param  EventListingDue  $due  What is due there: a post, a change or a cancel.
     */
    public function __construct(
        public PublicId $eventId,
        public string $eventTitle,
        public EventPublisherSummary $publisher,
        public EventListingDue $due,
    ) {}

    /**
     * The answer for what a listing is.
     *
     * @param  EventListingFacts  $facts  What the queue found.
     */
    public static function of(EventListingFacts $facts): self
    {
        return new self($facts->eventId, $facts->eventTitle, new EventPublisherSummary($facts->placeId, $facts->placeName), $facts->due);
    }
}
