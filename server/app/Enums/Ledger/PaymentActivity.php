<?php

declare(strict_types=1);

namespace App\Enums\Ledger;

/**
 * What a line of the type `payment` in a person's activity says happened (docs/design.md ADM-2, PAY-5,
 * PAY-10).
 */
enum PaymentActivity: string
{
    /** A payment the person made was received. */
    case Received = 'received';

    /** Money of a payment the person made was given back. */
    case Refunded = 'refunded';
}
