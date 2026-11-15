<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

use App\Enums\EventGround\AgeLine;

/**
 * An event's line for one age band, as the bands are set now (docs/design.md AGE-2, AGE-4): the band, from
 * the age it starts at up to, but not including, the age it ends at, and its line. A band with no line of
 * its own reads `alone`.
 */
final readonly class CalendarAgeLine
{
    /**
     * @param  int  $fromAge  The first age of the band, in whole years.
     * @param  ?int  $untilAge  The first age past the band; null for the last.
     * @param  AgeLine  $line  Its line.
     */
    public function __construct(
        public int $fromAge,
        public ?int $untilAge,
        public AgeLine $line,
    ) {}
}
