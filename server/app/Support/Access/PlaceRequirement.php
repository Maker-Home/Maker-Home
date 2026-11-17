<?php

declare(strict_types=1);

namespace App\Support\Access;

use App\Models\Areas\Area;
use App\Models\Certifications\Certification;

/**
 * One certification a tool or an area requires, as its read shows it (docs/design.md CERT-2): its own,
 * which a tool always asks for and an area asks for only where it marks it as required, or one an area
 * above marks as required, naming that area.
 */
final readonly class PlaceRequirement
{
    /**
     * @param  Certification  $certification  The certification.
     * @param  bool  $required  Whether it is asked of everyone who comes in: always for a tool's own and one from above.
     * @param  ?Area  $from  The area above that marks it as required; null for the place's own.
     */
    public function __construct(
        public Certification $certification,
        public bool $required,
        public ?Area $from,
    ) {}
}
