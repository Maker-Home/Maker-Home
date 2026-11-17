<?php

declare(strict_types=1);

namespace App\Http\Resources\Access;

use App\Http\Resources\Areas\AreaSummary;
use App\Http\Resources\Certifications\CertificationSummary;
use App\Support\Access\PlaceRequirement as Requirement;

/**
 * One certification a tool or an area requires, in its read (docs/design.md CERT-2): the place's own, or
 * one an area above marks as required, naming that area.
 */
final readonly class PlaceRequirement
{
    /**
     * @param  CertificationSummary  $certification  The certification.
     * @param  bool  $required  True where it is asked of everyone who comes in: every one a tool lists, one an area marks as required, and one from above. False for one attached to an area and not marked, which lets its holder come in.
     * @param  ?AreaSummary  $area  The area above that marks it as required; null for the place's own.
     */
    public function __construct(
        public CertificationSummary $certification,
        public bool $required,
        public ?AreaSummary $area,
    ) {}

    /**
     * The answer for one requirement.
     *
     * @param  Requirement  $requirement  The requirement.
     */
    public static function of(Requirement $requirement): self
    {
        return new self(CertificationSummary::of($requirement->certification), $requirement->required, AreaSummary::of($requirement->from));
    }

    /**
     * The answers for a place's requirements, in their order.
     *
     * @param  list<Requirement>  $requirements  The requirements.
     * @return list<self>
     */
    public static function list(array $requirements): array
    {
        return array_map(self::of(...), $requirements);
    }
}
