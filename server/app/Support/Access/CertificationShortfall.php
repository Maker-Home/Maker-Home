<?php

declare(strict_types=1);

namespace App\Support\Access;

use App\Enums\Access\AccessReason;
use App\Models\Areas\Area;
use App\Models\Certifications\Certification;
use App\Services\Access\AccessDecision;

/**
 * One thing a person lacks of what a place asks for (docs/design.md CERT-2, ACC-2 step 7, ACC-3, P11), as
 * {@see AccessDecision} found it: a certification the tool lists, or that an area on the way marks as
 * required, not held (`certificationMissing`) or expired and still renewable (`certificationExpired`);
 * or, at an area on the way that marks none as required, none held of the certifications attached to it
 * or to anything inside it (`certificationMissing`, naming the area and the certifications any one of
 * which would do). Its certification carries the program that grants it and the one that refreshes it,
 * read already, for the words.
 */
final readonly class CertificationShortfall
{
    /**
     * @param  AccessReason  $reason  `certificationMissing` or `certificationExpired`.
     * @param  ?Certification  $certification  The certification lacking; null where any of the area's would do.
     * @param  ?Area  $area  The area that asks: the one that marks it as required, or whose certifications
     *                       none is held of; null for one the tool lists.
     * @param  list<Certification>  $choices  The certifications any one of which would do, by name, at most
     *                                        {@see PlaceCertifications::MOST_CHOICES}; empty where one certification lacks.
     *
     * @throws \InvalidArgumentException When the facts do not fit together.
     */
    public function __construct(
        public AccessReason $reason,
        public ?Certification $certification,
        public ?Area $area,
        public array $choices = [],
    ) {
        if (! in_array($reason, [AccessReason::CertificationMissing, AccessReason::CertificationExpired], true)) {
            throw new \InvalidArgumentException('A certification lacks as missing or as expired.');
        }
        if (($certification === null) === ($choices === []) || ($certification === null && ($area === null || $reason !== AccessReason::CertificationMissing))) {
            throw new \InvalidArgumentException('One certification lacks, or none of an area\'s is held, which is missing.');
        }
    }
}
