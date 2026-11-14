<?php

declare(strict_types=1);

namespace App\Enums\Ledger;

/**
 * Where an order to pay credit out stands (docs/design.md PAY-41): worked out from its confirmation, its
 * age and the setting of how long an order waits, when it is asked, and never stored.
 */
enum LedgerPayoutOrderState: string
{
    /** Not confirmed yet, and young enough to be confirmed. */
    case Waiting = 'waiting';

    /** Confirmed as made: the credit was spent by its amount. */
    case Confirmed = 'confirmed';

    /** Not confirmed, and older than an order may wait: it can no longer be confirmed, and a new order is made instead. */
    case Lapsed = 'lapsed';
}
