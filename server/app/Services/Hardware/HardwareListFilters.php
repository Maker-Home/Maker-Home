<?php

declare(strict_types=1);

namespace App\Services\Hardware;

use App\Enums\Catalogue\HardwareType;
use App\Enums\Hardware\HardwareState;

/**
 * Which hardware the list of hardware keeps (docs/design.md HW-5, ADM-1), as the list and a piece's place in
 * it both take it ({@see HardwareList}): each filter optional, each narrowing the caller's reach and never
 * widening it.
 */
final readonly class HardwareListFilters
{
    /**
     * @param  ?HardwareType  $type  Only hardware of this type; null for every type.
     * @param  list<HardwareState>  $states  Only hardware that stands in one of these now; none for every state.
     * @param  ?string  $areaId  Only hardware that belongs to this area or to an area inside it, by its id; null for any.
     * @param  ?string  $locationId  Only hardware located at this tool or area, by its id; null for any.
     * @param  bool  $retired  Only the pieces retired; false for only those not retired.
     */
    public function __construct(
        public ?HardwareType $type = null,
        public array $states = [],
        public ?string $areaId = null,
        public ?string $locationId = null,
        public bool $retired = false,
    ) {}
}
