<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\Items\UnitOccupancy;
use App\Models\Items\ItemUnit;

/**
 * Which units of extra items are held (docs/design.md SVC-2, SVC-8, SVC-12), as the holdings answer
 * it: a unit is held from the moment a holding takes it, its charge not yet settled included, until an
 * admin confirms it empty, whatever the state of the holding's payment; a take undone frees it at once.
 * Derived from the holdings when asked, never stored on the unit.
 */
final readonly class HeldUnits implements UnitOccupancy
{
    /**
     * @param  RecurringItemReader  $holdings  The holdings.
     */
    public function __construct(private RecurringItemReader $holdings) {}

    /**
     * The units held, of those given.
     *
     * @param  list<ItemUnit>  $units  The units asked about.
     * @return list<int> The row keys of those held, in the order given.
     */
    #[\Override]
    public function getOccupancy(array $units): array
    {
        $held = $this->holdings->heldUnitKeys(array_map(static fn (ItemUnit $unit): int => $unit->id, $units));

        return array_values(array_filter(array_map(static fn (ItemUnit $unit): int => $unit->id, $units), static fn (int $key): bool => in_array($key, $held, true)));
    }
}
