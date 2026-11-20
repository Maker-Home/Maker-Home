<?php

declare(strict_types=1);

namespace App\Http\Resources\EventListings;

use App\Support\EventListings\EventListingPlace;
use App\Support\PublicId;

/**
 * A place an event is posted to, named, as the API gives it beside a listing (docs/design.md EVT-13,
 * EVT-38): its plugin's id and name.
 */
final readonly class EventPublisherSummary
{
    /**
     * @param  PublicId  $id  The place's id, its plugin's.
     * @param  string  $name  The place's name, its plugin's.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
    ) {}

    /**
     * The answer for a place.
     *
     * @param  EventListingPlace  $place  The place.
     */
    public static function of(EventListingPlace $place): self
    {
        return new self($place->id(), $place->name());
    }
}
