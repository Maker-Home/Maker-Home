<?php

declare(strict_types=1);

namespace App\Services\BillingSwitch;

use App\Models\Items\RecurringItem;
use App\Models\People\Person;

/**
 * What the count of the racks brought already (docs/design.md MIG-28): a running holding of an item with
 * no numbered units for one holder, whoever bills it now, the store or this system once it was switched.
 * A second run of the same count asks it, so a row brought once is never brought again, before or after
 * its switch. A holding of a unit is asked of the unit's holder.
 */
final readonly class BroughtRecurringItems
{
    /**
     * Whether a holder holds a holding of an item with no unit, not undone and not asked to end, billed by
     * either system.
     *
     * @param  Person  $holder  The holder.
     * @param  int  $itemKey  The item's row key.
     */
    public function holds(Person $holder, int $itemKey): bool
    {
        return RecurringItem::query()
            ->where('holder_person_id', $holder->id)
            ->where('item_id', $itemKey)
            ->whereNull('item_unit_id')
            ->whereNull('undone_at')
            ->whereNull('ending_asked_at')
            ->exists();
    }
}
