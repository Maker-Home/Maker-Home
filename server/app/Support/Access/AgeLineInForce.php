<?php

declare(strict_types=1);

namespace App\Support\Access;

use App\Enums\EventGround\AgeLine;
use App\Models\Areas\Area;
use App\Support\People\AgeBand;

/**
 * The line in force for one age band at a tool or an area (docs/design.md AGE-4, PRM-13): the place's
 * own, and the strictest of its own and of each area above it, with the area it comes from. A band with no
 * line of its own reads alone.
 */
final readonly class AgeLineInForce
{
    /**
     * @param  AgeBand  $band  The band, as the bands are set now.
     * @param  AgeLine  $own  The place's own line for it; alone where it has none.
     * @param  AgeLine  $inForce  The strictest of its own and of each area above it.
     * @param  ?Area  $from  The area above whose line is in force; null where it is the place's own, or every line is alone.
     */
    public function __construct(
        public AgeBand $band,
        public AgeLine $own,
        public AgeLine $inForce,
        public ?Area $from,
    ) {}
}
