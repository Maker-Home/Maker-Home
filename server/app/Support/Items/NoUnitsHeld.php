<?php

declare(strict_types=1);

namespace App\Support\Items;

use App\Contracts\Items\UnitOccupancy;
use App\Contracts\Stubs\StubBinding;
use App\Models\Items\ItemUnit;

/**
 * Which units are held, until the holdings part binds its own (docs/design.md SVC-12): nothing can hold a
 * unit yet, so none is, and every unit not retired is free.
 */
final readonly class NoUnitsHeld implements StubBinding, UnitOccupancy
{
    /**
     * None is held.
     *
     * @param  list<ItemUnit>  $units  The units asked about.
     * @return list<int>
     */
    #[\Override]
    public function getOccupancy(array $units): array
    {
        return [];
    }
}
