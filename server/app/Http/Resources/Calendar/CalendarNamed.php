<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

/**
 * A room, a category or a course an event names, as the API gives it beside the event (docs/design.md
 * EVT-1, EVT-25, EVT-29): its id and the name the organization gave it.
 */
final readonly class CalendarNamed
{
    /**
     * @param  string  $id  Its id.
     * @param  string  $name  What the organization calls it.
     */
    public function __construct(
        public string $id,
        public string $name,
    ) {}
}
