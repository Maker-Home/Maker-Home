<?php

declare(strict_types=1);

namespace App\Support\Items;

use App\Enums\Items\UnitState;

/**
 * What a list of an item's units is kept to (docs/design.md SVC-14): units in some states, units at one
 * place, each left empty keeping every unit, and those not retired or the retired ones alone.
 */
final readonly class ItemUnitFilter
{
    /**
     * @param  list<UnitState>  $states  Only units in one of these states; none for every state.
     * @param  ?string  $location  Only units at exactly this place; null for every place.
     * @param  bool  $retired  Only the units retired; false for those not retired.
     */
    public function __construct(
        public array $states = [],
        public ?string $location = null,
        public bool $retired = false,
    ) {}
}
