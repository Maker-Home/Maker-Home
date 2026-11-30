<?php

declare(strict_types=1);

namespace App\Http\Resources\Access;

use App\Http\Resources\Reference;
use App\Support\Access\PlaceRequirement as Requirement;
use App\Support\Contract\References;

/**
 * One certification a tool or an area requires, in its read (docs/design.md CERT-2): the place's own, or
 * one an area above marks as required, naming that area.
 */
final readonly class PlaceRequirement
{
    /**
     * @param  Reference  $certification  The certification.
     * @param  bool  $required  True where it is asked of everyone who comes in: every one a tool lists, one an area marks as required, and one from above. False for one attached to an area and not marked, which lets its holder come in.
     * @param  ?Reference  $area  The area above that marks it as required; null for the place's own.
     */
    public function __construct(
        #[References('certification')] public Reference $certification,
        public bool $required,
        #[References('area')] public ?Reference $area,
    ) {}

    /**
     * The answer for one requirement.
     *
     * @param  Requirement  $requirement  The requirement.
     */
    public static function of(Requirement $requirement): self
    {
        return new self(Reference::of($requirement->certification), $requirement->required, Reference::ofAny($requirement->from));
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
