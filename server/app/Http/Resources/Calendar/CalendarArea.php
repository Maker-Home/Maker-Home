<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

use App\Http\Resources\Reference;
use App\Support\Contract\References;

/**
 * One area an event books, as the API gives it (docs/design.md EVT-25): the area, by its id and name,
 * and the part of the event it is held for, or null times for the whole event.
 */
final readonly class CalendarArea
{
    /**
     * @param  Reference  $area  The area.
     * @param  ?\DateTimeInterface  $startsAt  The start of the part it is held for; null for the whole event.
     * @param  ?\DateTimeInterface  $endsAt  The end of the part; null for the whole event.
     */
    public function __construct(
        #[References('area')] public Reference $area,
        public ?\DateTimeInterface $startsAt,
        public ?\DateTimeInterface $endsAt,
    ) {}
}
