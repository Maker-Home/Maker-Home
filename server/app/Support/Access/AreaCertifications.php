<?php

declare(strict_types=1);

namespace App\Support\Access;

use App\Contracts\Access\AccessCertifications;
use App\Models\Areas\Area;
use App\Models\Certifications\Certification;

/**
 * What one area on the way to a place asks of whoever comes in (docs/design.md CERT-2, ACC-2 step 7): the
 * certifications it marks as required, and the certifications attached to it or to any tool or area inside
 * it, not retired, any one of which lets a person come in. Read at the check through
 * {@see AccessCertifications}; nothing of it is kept (P6).
 */
final readonly class AreaCertifications
{
    /**
     * @param  Area  $area  The area.
     * @param  list<Certification>  $required  The certifications it marks as required, by name, each with its programs read.
     * @param  list<int>  $inside  The row keys of every certification attached to it or to anything inside it.
     * @param  list<Certification>  $choices  The first of those by name, at most
     *                                        {@see PlaceCertifications::MOST_CHOICES}; empty where it marks one as
     *                                        required, since then the required one decides.
     */
    public function __construct(
        public Area $area,
        public array $required,
        public array $inside,
        public array $choices,
    ) {}
}
