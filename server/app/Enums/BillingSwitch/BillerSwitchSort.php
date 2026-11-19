<?php

declare(strict_types=1);

namespace App\Enums\BillingSwitch;

/**
 * The orders the list of the move off the import source can be asked for in, beside its own order by the
 * member's name (docs/design.md MIG-16, API-5): by the last day paid for, a membership with none coming
 * last.
 */
enum BillerSwitchSort: string
{
    /** By the last day paid for, first to last. */
    case PaidThrough = 'paidThrough';
}
