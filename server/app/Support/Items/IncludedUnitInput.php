<?php

declare(strict_types=1);

namespace App\Support\Items;

use App\Enums\Items\IncludedUnitType;

/**
 * One row of an item's included units, as it is to be set (docs/design.md SVC-11, MEM-3): what it is
 * included with, that record's id as it arrived, and how many units.
 */
final readonly class IncludedUnitInput
{
    /**
     * @param  IncludedUnitType  $type  What the units are included with.
     * @param  string  $recordId  The public id of the record the type names: the plan's, the role's or the certification's.
     * @param  int  $units  How many units, one or more.
     */
    public function __construct(
        public IncludedUnitType $type,
        public string $recordId,
        public int $units,
    ) {}
}
