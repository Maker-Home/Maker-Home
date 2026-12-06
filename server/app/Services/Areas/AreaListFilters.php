<?php

declare(strict_types=1);

namespace App\Services\Areas;

/**
 * Which areas the list of areas keeps (docs/design.md ACC-29, ACC-12, ADM-1), as the list and an area's
 * place in it both take it ({@see AreaList}): each filter optional, each narrowing the caller's reach and
 * never widening it.
 */
final readonly class AreaListFilters
{
    /**
     * @param  ?string  $parentId  Only the areas directly inside this one, by its id; null for any.
     * @param  ?bool  $inService  Only the areas in service, or only those out of it; null for both.
     * @param  bool  $manageable  Only the areas the caller may manage.
     * @param  bool  $retired  Only the areas retired; false for only those not retired.
     */
    public function __construct(
        public ?string $parentId = null,
        public ?bool $inService = null,
        public bool $manageable = false,
        public bool $retired = false,
    ) {}
}
