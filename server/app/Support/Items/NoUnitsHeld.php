<?php

declare(strict_types=1);

namespace App\Support\Items;

use App\Contracts\Items\UnitOccupancy;
use App\Contracts\Stubs\StubBinding;
use App\Models\Items\ItemUnit;

/**
 * The stand-in for which units are held (SVC-12): none is, so every unit not retired is free.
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
