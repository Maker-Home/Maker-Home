<?php

declare(strict_types=1);

namespace App\Http\Resources\EventListings;

use App\Enums\Events\EventType;
use App\Support\EventListings\EventListingDestination;
use App\Support\PublicId;

/**
 * A destination an event can be posted to, as the API gives it (docs/design.md EVT-13, EVT-38): its plugin's id
 * and name, and whether it posts each type of event by default.
 */
final readonly class EventPublisher
{
    /**
     * @param  PublicId  $id  The destination's id, its plugin's.
     * @param  string  $name  The destination's name, its plugin's.
     * @param  EventPublisherDefaults  $defaults  Whether it posts each type of event where whoever manages the event chose nothing for it.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public EventPublisherDefaults $defaults,
    ) {}

    /**
     * The answer for a destination.
     *
     * @param  EventListingDestination  $destination  The destination.
     * @param  array<value-of<EventType>, bool>  $defaults  Whether it posts each type by default, by the type's value.
     */
    public static function of(EventListingDestination $destination, array $defaults): self
    {
        return new self($destination->id(), $destination->name(), EventPublisherDefaults::of($defaults));
    }
}
