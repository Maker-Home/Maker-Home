<?php

declare(strict_types=1);

namespace App\Support\Queues;

use App\Enums\EventListings\EventListingDue;
use App\Support\PublicId;

/**
 * What an item of the queue of listings to post is about (docs/design.md EVT-38, QUE-2, QUE-3): the event,
 * the place it is posted to, and what is due there. Computed when the item is read.
 */
final readonly class EventListingFacts
{
    /**
     * @param  PublicId  $eventId  The event's id, the first of its run for a run of repeats.
     * @param  string  $eventTitle  What the event is called.
     * @param  PublicId  $placeId  The place's id.
     * @param  string  $placeName  The place's name.
     * @param  EventListingDue  $due  What is due: a post, a change or a cancel.
     */
    public function __construct(
        public PublicId $eventId,
        public string $eventTitle,
        public PublicId $placeId,
        public string $placeName,
        public EventListingDue $due,
    ) {}
}
