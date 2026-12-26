<?php

declare(strict_types=1);

namespace App\Http\Resources\SessionChangeRequests;

use App\Http\Resources\Calendar\CalendarArea;
use App\Support\Contract\Example;

/**
 * What a request to move a session asks (EVT-11, EVT-25): its start, its end and the areas it
 * would book, as they would stand.
 */
#[Example(['startsAt' => '2030-05-18T18:00:00Z', 'endsAt' => '2030-05-18T21:00:00Z'])]
final readonly class SessionChangeRequestMove
{
    /**
     * @param  \DateTimeInterface  $startsAt  The start asked.
     * @param  \DateTimeInterface  $endsAt  The end asked, later than its start, worked out when it was asked where none was sent.
     * @param  list<CalendarArea>  $areas  The areas it would book, in order, each with its part; none for a place that is no area.
     */
    public function __construct(
        public \DateTimeInterface $startsAt,
        public \DateTimeInterface $endsAt,
        public array $areas,
    ) {}
}
