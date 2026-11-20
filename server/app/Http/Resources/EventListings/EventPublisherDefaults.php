<?php

declare(strict_types=1);

namespace App\Http\Resources\EventListings;

use App\Enums\Events\EventType;

/**
 * Whether a place posts each type of event by default (docs/design.md EVT-38, EVT-1): where whoever manages
 * an event chose nothing for the place, a class is posted there as `class` says and a general event as
 * `generalEvent` says. A place an admin never set posts both.
 */
final readonly class EventPublisherDefaults
{
    /**
     * @param  bool  $class  Whether a class is posted there by default.
     * @param  bool  $generalEvent  Whether a general event is posted there by default.
     */
    public function __construct(
        public bool $class,
        public bool $generalEvent,
    ) {}

    /**
     * The answer for a place's defaults by type.
     *
     * @param  array<value-of<EventType>, bool>  $defaults  Whether it posts each type, by the type's value.
     */
    public static function of(array $defaults): self
    {
        return new self($defaults[EventType::ClassOfCourse->value] ?? true, $defaults[EventType::GeneralEvent->value] ?? true);
    }
}
