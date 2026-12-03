<?php

declare(strict_types=1);

namespace App\Http\Resources\RecurringItems;

use App\Http\Resources\Items\ItemUnit;

/**
 * A unit of an extra item with who holds it, as the API gives it (docs/design.md SVC-12, SVC-14): what
 * answers "whose unit is this?". The unit, with where it stands today; and the holding that holds it, which
 * names its holder, given only to a caller who may see that holder's account and null for any other or where
 * no holding holds it.
 */
final readonly class ItemUnitHolding
{
    /**
     * @param  ItemUnit  $unit  The unit.
     * @param  ?RecurringItem  $holding  The holding that holds it; null where none does, or the caller may not be given it.
     */
    public function __construct(
        public ItemUnit $unit,
        public ?RecurringItem $holding,
    ) {}
}
