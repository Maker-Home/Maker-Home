<?php

declare(strict_types=1);

namespace App\Support\Access;

use App\Models\Areas\Area;
use App\Support\Hours\WeeklyHours;

/**
 * The hours of one area of a place's chain that has hours (docs/design.md ACC-16): an area's hours hold
 * for everything inside it, so a member at a place is held to those of the place's own area and of every
 * area above it.
 */
final readonly class AreaHoursInForce
{
    /**
     * @param  Area  $area  The area.
     * @param  WeeklyHours  $hours  Its hours, never none.
     *
     * @throws \InvalidArgumentException For no hours, which is an area open at every hour and so none in force.
     */
    public function __construct(
        public Area $area,
        public WeeklyHours $hours,
    ) {
        if ($hours->isEmpty()) {
            throw new \InvalidArgumentException('An area open at every hour has no hours in force.');
        }
    }
}
