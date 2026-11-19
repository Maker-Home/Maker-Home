<?php

declare(strict_types=1);

namespace App\Http\Resources\EventListings;

/**
 * A page of the places an event can be posted to now (docs/design.md EVT-13, EVT-38), by name.
 */
final readonly class EventPublisherList
{
    /**
     * @param  list<EventPublisher>  $items  The places.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
