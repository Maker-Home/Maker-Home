<?php

declare(strict_types=1);

namespace App\Http\Resources\Queues;

use App\Enums\EventListings\EventListingDue;
use App\Http\Resources\Reference;
use App\Support\Contract\References;
use App\Support\Queues\EventListingFacts;

/**
 * What a listing to post by hand is, as the API gives it on an item of the queue of listings to post
 * (docs/design.md EVT-38): its event, its place and what is due there.
 */
final readonly class QueueItemEventListing
{
    /**
     * @param  Reference  $event  The event's id, the first of its run for a run of repeats.
     * @param  Reference  $publisher  The place it is posted to.
     * @param  EventListingDue  $due  What is due there: a post, a change or a cancel.
     */
    public function __construct(
        #[References('event')] public Reference $event,
        #[References('eventPublisher')] public Reference $publisher,
        public EventListingDue $due,
    ) {}

    /**
     * The answer for what a listing is.
     *
     * @param  EventListingFacts  $facts  What the queue found.
     */
    public static function of(EventListingFacts $facts): self
    {
        return new self(Reference::byId($facts->eventId, $facts->eventTitle), Reference::byId($facts->placeId, $facts->placeName), $facts->due);
    }
}
