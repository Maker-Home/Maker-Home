<?php

declare(strict_types=1);

namespace App\Support\Areas;

use App\Models\Requirements\Requirement;

/**
 * One requirement a place asks (docs/design.md ACC-30), with the area that lists it: the place's own area, or
 * an area above it, or for a place in no area an area at the top.
 */
final readonly class AreaRequirement
{
    /**
     * @param  Requirement  $requirement  The requirement, a row of the area's list.
     * @param  int  $areaKey  The row key of the area that lists it.
     */
    public function __construct(
        public Requirement $requirement,
        public int $areaKey,
    ) {}
}
