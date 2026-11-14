<?php

declare(strict_types=1);

namespace App\Support\Services;

use App\Contracts\Seams\SeamDefault;
use App\Contracts\Services\UnitOccupancy;
use App\Models\Services\ServiceUnit;

/**
 * Which units are held, until the holdings part binds its own (docs/design.md SVC-12): nothing can hold a
 * unit yet, so none is, and every unit not retired is free.
 */
final readonly class NoUnitsHeld implements SeamDefault, UnitOccupancy
{
    /**
     * None is held.
     *
     * @param  list<ServiceUnit>  $units  The units asked about.
     * @return list<int>
     */
    #[\Override]
    public function heldOf(array $units): array
    {
        return [];
    }
}
