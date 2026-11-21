<?php

declare(strict_types=1);

namespace App\Http\Resources\RecurringItems;

use App\Http\Resources\Items\ItemUnit;
use App\Support\Contract\Derived;

/**
 * A unit of an extra item with who holds it, as the API gives it (docs/design.md SVC-12): what answers
 * "whose tote is this?". The unit; the holding that holds it, which names its holder, given only to a
 * caller who may see that holder's account and null for any other or where no holding holds it; and
 * whether it is paid, that is held by a holding paid through today.
 */
final readonly class ItemUnitHolding
{
    /**
     * @param  ItemUnit  $unit  The unit.
     * @param  ?RecurringItem  $holding  The holding that holds it; null where none does, or the caller may not be given it.
     * @param  bool  $paid  Whether it is held by a holding paid through today.
     */
    public function __construct(
        public ItemUnit $unit,
        public ?RecurringItem $holding,
        #[Derived] public bool $paid,
    ) {}
}
