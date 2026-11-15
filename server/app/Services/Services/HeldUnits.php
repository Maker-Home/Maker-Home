<?php

declare(strict_types=1);

namespace App\Services\Services;

use App\Contracts\Services\UnitOccupancy;
use App\Models\Services\ServiceUnit;

/**
 * Which units of extra services are held (docs/design.md SVC-2, SVC-8, SVC-12), as the holdings answer
 * it: a unit is held from the moment a holding takes it, its charge not yet settled included, until an
 * admin confirms it empty, whatever the state of the holding's payment; a take undone frees it at once.
 * Derived from the holdings when asked, never stored on the unit.
 */
final readonly class HeldUnits implements UnitOccupancy
{
    /**
     * @param  ServiceHoldingReader  $holdings  The holdings.
     */
    public function __construct(private ServiceHoldingReader $holdings) {}

    /**
     * The units held, of those given.
     *
     * @param  list<ServiceUnit>  $units  The units asked about.
     * @return list<int> The row keys of those held, in the order given.
     */
    #[\Override]
    public function heldOf(array $units): array
    {
        $held = $this->holdings->heldUnitKeys(array_map(static fn (ServiceUnit $unit): int => $unit->id, $units));

        return array_values(array_filter(array_map(static fn (ServiceUnit $unit): int => $unit->id, $units), static fn (int $key): bool => in_array($key, $held, true)));
    }
}
