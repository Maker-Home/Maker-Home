<?php

declare(strict_types=1);

namespace App\Support\Items;

use App\Enums\Items\IncludedUnitType;
use App\Models\Items\ItemIncludedUnit;
use App\Models\Memberships\Plan;

/**
 * A row of an item's included units read with the record it is included with (docs/design.md SVC-11): its
 * type, the row, and the plan for a row of the type `plan`.
 */
final readonly class IncludedWith
{
    /**
     * @param  IncludedUnitType  $type  What the units are included with.
     * @param  ItemIncludedUnit  $row  The row.
     * @param  Plan  $plan  The plan that includes them.
     */
    public function __construct(
        public IncludedUnitType $type,
        public ItemIncludedUnit $row,
        public Plan $plan,
    ) {}

    /**
     * The name of what the units are included with, as a person reads it: the plan's name.
     */
    public function name(): string
    {
        return $this->plan->name;
    }
}
