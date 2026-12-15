<?php

declare(strict_types=1);

namespace App\Support\Calendar;

/**
 * A time an area is taken by a private session, as `<x-calendar.busy>` draws it in the month and the week
 * (docs/design.md EVT-26): the area's name and the times, and nothing else, since the server answers
 * nothing else of it. It is no session of the calendar and links to nothing.
 */
final readonly class CalendarBusyTime
{
    /**
     * @param  string  $area  The area's name.
     * @param  \DateTimeImmutable  $starts  When it is taken from, in the organization's time zone.
     * @param  \DateTimeImmutable  $ends  When it is free again, in the organization's time zone.
     * @param  string  $day  The day it starts on, `Y-m-d`, as the server tells it.
     */
    public function __construct(
        public string $area,
        public \DateTimeImmutable $starts,
        public \DateTimeImmutable $ends,
        private string $day,
    ) {}

    /**
     * When it is, as a line of the calendar says it: "9:00 am to 12:00 pm".
     */
    public function when(): string
    {
        return $this->starts->format('g:i a').' to '.$this->ends->format('g:i a');
    }

    /**
     * When and where, as the line's one row under its words: "9:00 am to 12:00 pm · Wood shop".
     */
    public function whenAndWhere(): string
    {
        return $this->when().' · '.$this->area;
    }

    /**
     * The day it stands on, as `Y-m-d`, which the list and the month group by.
     */
    public function day(): string
    {
        return $this->day;
    }
}
