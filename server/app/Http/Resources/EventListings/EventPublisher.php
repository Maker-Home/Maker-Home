<?php

declare(strict_types=1);

namespace App\Http\Resources\EventListings;

use App\Enums\Events\EventType;
use App\Support\EventListings\EventListingPlace;
use App\Support\PublicId;

/**
 * A place an event can be posted to, as the API gives it (docs/design.md EVT-13, EVT-38): its plugin's id
 * and name, and whether it posts each type of event by default.
 */
final readonly class EventPublisher
{
    /**
     * @param  PublicId  $id  The place's id, its plugin's.
     * @param  string  $name  The place's name, its plugin's.
     * @param  EventPublisherDefaults  $defaults  Whether it posts each type of event where whoever manages the event chose nothing for it.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public EventPublisherDefaults $defaults,
    ) {}

    /**
     * The answer for a place.
     *
     * @param  EventListingPlace  $place  The place.
     * @param  array<value-of<EventType>, bool>  $defaults  Whether it posts each type by default, by the type's value.
     */
    public static function of(EventListingPlace $place, array $defaults): self
    {
        return new self($place->id(), $place->name(), EventPublisherDefaults::of($defaults));
    }
}
