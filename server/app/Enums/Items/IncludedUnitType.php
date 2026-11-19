<?php

declare(strict_types=1);

namespace App\Enums\Items;

/**
 * What a row of an item's included units is included with (docs/design.md SVC-11, MEM-3). The property
 * the type names carries that record: a row of the type `plan` carries its `plan`.
 */
enum IncludedUnitType: string
{
    /** A plan: the units are for the membership on it as a whole, however many people it covers. */
    case Plan = 'plan';
}
