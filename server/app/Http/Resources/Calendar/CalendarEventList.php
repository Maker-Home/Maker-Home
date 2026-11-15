<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

/**
 * One page of the calendar (docs/design.md EVT-2, API-5): the published events with a meeting that starts
 * on a day of the span asked, each once, in the order of the first such meeting.
 */
final readonly class CalendarEventList
{
    /**
     * @param  list<CalendarEvent>  $items  The events.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
