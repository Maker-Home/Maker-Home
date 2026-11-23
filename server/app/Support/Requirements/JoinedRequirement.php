<?php

declare(strict_types=1);

namespace App\Support\Requirements;

use App\Models\Areas\Area;
use App\Models\Requirements\Requirement;

/**
 * One requirement of the joined list a certification is granted on (docs/design.md CERT-15, ACC-30): a row of the
 * certification's own list, or of the list of an area that marks it as required or of an area above that one,
 * with the area that lists it.
 */
final readonly class JoinedRequirement
{
    /**
     * @param  Requirement  $requirement  The requirement, a row of its holder's list.
     * @param  ?Area  $area  The area that lists it; null where the certification does.
     */
    public function __construct(
        public Requirement $requirement,
        public ?Area $area,
    ) {}
}
