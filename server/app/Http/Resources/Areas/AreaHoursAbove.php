<?php

declare(strict_types=1);

namespace App\Http\Resources\Areas;

use App\Http\Resources\Hours\HoursPeriod;

/**
 * The weekly hours of an area above another, as the API gives them in that area's answer (docs/design.md
 * ACC-16): an area's hours hold for everything inside it.
 */
final readonly class AreaHoursAbove
{
    /**
     * @param  AreaSummary  $area  The area above.
     * @param  list<HoursPeriod>  $hours  Its own hours, Monday first, then by the time each period opens.
     */
    public function __construct(
        public AreaSummary $area,
        public array $hours,
    ) {}
}
