<?php

declare(strict_types=1);

namespace App\Http\Resources\Events;

/**
 * What a cancel or a move of an event would change for each of the three choices of the usual calendars
 * (docs/design.md EVT-15): this event, this and following events, or all events of its run.
 */
final readonly class EventRangeCounts
{
    /**
     * @param  EventRangeCount  $thisEvent  The event alone: one event, or none where it is canceled or over.
     * @param  ?EventRangeCount  $thisAndFollowing  The event and every event of its run that starts after it; null for an event of no run.
     * @param  ?EventRangeCount  $allEvents  Every event of its run that has not started; null for an event of no run.
     */
    public function __construct(
        public EventRangeCount $thisEvent,
        public ?EventRangeCount $thisAndFollowing,
        public ?EventRangeCount $allEvents,
    ) {}
}
