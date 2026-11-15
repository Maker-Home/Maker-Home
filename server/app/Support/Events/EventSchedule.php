<?php

declare(strict_types=1);

namespace App\Support\Events;

/**
 * An event's times and place as a caller sent them (docs/design.md EVT-8, EVT-15, EVT-25): every meeting
 * it has from now, where it is, and why it moved, which a published event gives.
 */
final readonly class EventSchedule
{
    /**
     * @param  list<MeetingInput>  $meetings  One to sixty meetings.
     * @param  EventPlaceInput  $place  Where it is.
     * @param  ?string  $reason  Why it moved; null where none is given.
     */
    public function __construct(
        public array $meetings,
        public EventPlaceInput $place,
        public ?string $reason,
    ) {}
}
