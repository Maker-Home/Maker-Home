<?php

declare(strict_types=1);

namespace App\Enums\Purchases;

/**
 * Where a purchase stands (docs/design.md PAY-2), worked out each time it is asked and never stored.
 */
enum PurchaseState: string
{
    /** It may still be paid or completed: its time is ahead, or a charge for it is not yet settled. */
    case Open = 'open';

    /** It was paid, or had nothing to pay, and what it bought is made. */
    case Completed = 'completed';

    /** Its time ran out with nothing paid. It is never open again. */
    case Expired = 'expired';

    /** The buyer canceled it before it was paid. */
    case Canceled = 'canceled';

    /** It was paid, and what it bought could not be given: the payment is refunded, or held as credit where it cannot be. */
    case Unfulfilled = 'unfulfilled';
}
