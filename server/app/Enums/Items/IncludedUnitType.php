<?php

declare(strict_types=1);

namespace App\Enums\Items;

/**
 * What a row of an item's included units is included with (docs/design.md SVC-11, MEM-3). The property
 * the type names carries that record: a row of the type `plan` carries its `plan`, one of the type `role`
 * its `role`, and one of the type `certification` its `certification`.
 */
enum IncludedUnitType: string
{
    /** A plan: the units are for the membership on it as a whole, however many people it covers. */
    case Plan = 'plan';

    /**
     * A role, held everywhere or for one area: the units are for each person who holds it, while they
     * hold it.
     */
    case Role = 'role';

    /**
     * A certification: the units are for each person who holds it, while their holding counts, current or
     * due for renewal.
     */
    case Certification = 'certification';
}
