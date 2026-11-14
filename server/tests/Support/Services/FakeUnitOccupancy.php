<?php

declare(strict_types=1);

namespace Tests\Support\Services;

use App\Contracts\Services\UnitOccupancy;
use App\Models\Services\ServiceUnit;

/**
 * Which units are held, for tests (docs/codingStandards.md, Tests): the units a test says are held, and no
 * other, in place of the holdings part, which is not built yet.
 */
final class FakeUnitOccupancy implements UnitOccupancy
{
    /** @var list<int> The row keys of the units held. */
    private array $held = [];

    /**
     * Hold a unit, as a holding would.
     *
     * @param  ServiceUnit  $unit  The unit.
     */
    public function hold(ServiceUnit $unit): void
    {
        $this->held[] = $unit->id;
    }

    /**
     * Those of the units given that a test held.
     *
     * @param  list<ServiceUnit>  $units  The units asked about.
     * @return list<int>
     */
    #[\Override]
    public function heldOf(array $units): array
    {
        $held = [];
        foreach ($units as $unit) {
            if (in_array($unit->id, $this->held, true)) {
                $held[] = $unit->id;
            }
        }

        return $held;
    }
}
