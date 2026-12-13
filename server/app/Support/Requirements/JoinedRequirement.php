<?php

declare(strict_types=1);

namespace App\Support\Requirements;

use App\Models\Areas\Area;
use App\Models\Requirements\Requirement;

/**
 * One requirement of the joined list a certification is granted on (docs/design.md CERT-15, ACC-30, AGR-4): a row
 * of the certification's own list, or of the list of an area that marks it as required or of an area above that
 * one, with the area that lists it; or an agreement required for entering the building and using tools, as an
 * unwritten row named as the marking area's, since a door there asks it.
 */
final readonly class JoinedRequirement
{
    /**
     * @param  Requirement  $requirement  The requirement, a row of its holder's list, or an unwritten row keyed below zero for an agreement required for entering.
     * @param  ?Area  $area  The area that lists it; null where the certification does.
     */
    public function __construct(
        public Requirement $requirement,
        public ?Area $area,
    ) {}
}
