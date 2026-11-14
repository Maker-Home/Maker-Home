<?php

declare(strict_types=1);

namespace App\Contracts\Services;

use App\Models\Services\ServiceUnit;
use App\Support\Services\NoUnitsHeld;

/**
 * Which units of an extra service are held (docs/design.md SVC-2, SVC-8, SVC-12): the one answer the
 * services part reads to tell a free unit from a held one, so that "the free units" is right before
 * holdings exist and after. A unit is held from the moment a holding takes it until admins confirm it is
 * empty, whatever the state of the holding's payment. It is derived when asked, never stored on the unit.
 *
 * Its default, {@see NoUnitsHeld}, answers that none is held; the holdings part binds its own.
 * A holder of the answer that takes a unit locks the unit's row first, as retiring a unit does, so a unit
 * is never retired as it is taken.
 */
interface UnitOccupancy
{
    /**
     * The units held, of those given.
     *
     * @param  list<ServiceUnit>  $units  The units asked about, of any service.
     * @return list<int> The row keys of those held, in the order given.
     */
    public function heldOf(array $units): array;
}
