<?php

declare(strict_types=1);

namespace App\Enums\Ledger;

/**
 * How a payment was made (docs/design.md PAY-5, PAY-12).
 */
enum LedgerPaymentMethod: string
{
    /** Through a payment plugin, whose payment company holds the payment under the system's own reference. */
    case Plugin = 'plugin';

    /** In cash, recorded by an admin (PAY-12). */
    case Cash = 'cash';

    /** By check, recorded by an admin (PAY-12). */
    case Check = 'check';

    /** By a bank transfer, recorded by an admin (PAY-12). */
    case Transfer = 'transfer';
}
