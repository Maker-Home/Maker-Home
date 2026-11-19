<?php

declare(strict_types=1);

namespace App\Support\Items;

use App\Enums\Items\IncludedUnitType;
use App\Models\Certifications\Certification;
use App\Models\Items\ItemIncludedUnit;
use App\Models\Memberships\Plan;
use App\Models\Permissions\Role;

/**
 * A row of an item's included units read with the record it is included with (docs/design.md SVC-11): its
 * type, the row, and the one record the type names: the plan, the role or the certification.
 */
final readonly class IncludedWith
{
    /**
     * @param  IncludedUnitType  $type  What the units are included with.
     * @param  ItemIncludedUnit  $row  The row.
     * @param  Plan|Role|Certification  $record  The plan, the role or the certification that includes them, as the type says.
     */
    public function __construct(
        public IncludedUnitType $type,
        public ItemIncludedUnit $row,
        public Plan|Role|Certification $record,
    ) {}

    /**
     * The name of what the units are included with, as a person reads it: the plan's, the role's or the
     * certification's name.
     */
    public function name(): string
    {
        return $this->record->name;
    }
}
