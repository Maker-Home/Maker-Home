<?php

declare(strict_types=1);

namespace App\Support\Items;

use App\Enums\Items\UnitState;

/**
 * What a list of an item's units is kept to (docs/design.md SVC-14): units in some states, and units at one
 * place. Each left empty keeps every unit.
 */
final readonly class ItemUnitFilter
{
    /**
     * @param  list<UnitState>  $states  Only units in one of these states; none for every state.
     * @param  ?string  $location  Only units at exactly this place; null for every place.
     */
    public function __construct(
        public array $states = [],
        public ?string $location = null,
    ) {}
}
