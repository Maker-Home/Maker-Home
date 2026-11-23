<?php

declare(strict_types=1);

namespace App\Http\Resources\Areas;

use App\Enums\EventGround\AgeLine;

/**
 * One age band's line that retiring an area would give the area that takes what uses it (docs/design.md
 * ACC-29, AGE-4), as setting an area's age lines takes it.
 */
final readonly class RetirementAgeLine
{
    /**
     * @param  int  $fromAge  The age the band starts at, in whole years: the band's name.
     * @param  AgeLine  $line  The retired area's line for the band, stricter than alone.
     */
    public function __construct(
        public int $fromAge,
        public AgeLine $line,
    ) {}
}
