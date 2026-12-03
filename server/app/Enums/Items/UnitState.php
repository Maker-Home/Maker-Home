<?php

declare(strict_types=1);

namespace App\Enums\Items;

/**
 * Where a numbered unit of an extra item stands today (docs/design.md SVC-14), derived from its holding, the
 * offers of its item's waitlist and whether it was retired, and never stored (P6).
 */
enum UnitState: string
{
    /** Held by a holding that is active: paid through today, or taken and its first charge not yet settled. */
    case Paid = 'paid';

    /** Held by a holding in grace: its last paid day has passed and it may still be paid. */
    case Overdue = 'overdue';

    /** Held by a holding that has expired or ended, so the unit is to be cleared by its clear-by day and then confirmed empty. */
    case ToClear = 'toClear';

    /** Held by nobody and kept for a live offer of the item's waitlist. */
    case Offered = 'offered';

    /** Held by nobody and kept for nobody. */
    case Free = 'free';

    /** Retired, so it is never free again. */
    case OutOfUse = 'outOfUse';
}
