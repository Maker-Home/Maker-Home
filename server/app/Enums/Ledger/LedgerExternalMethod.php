<?php

declare(strict_types=1);

namespace App\Enums\Ledger;

/**
 * How money changes hands outside the system (docs/design.md PAY-12, PAY-41): a payment an admin records,
 * or a credit paid out to its payer.
 */
enum LedgerExternalMethod: string
{
    /** In cash. */
    case Cash = 'cash';

    /** By check. */
    case Check = 'check';

    /** By a bank transfer. */
    case Transfer = 'transfer';

    /**
     * The method a payment made this way is recorded with.
     */
    public function paymentMethod(): LedgerPaymentMethod
    {
        return match ($this) {
            self::Cash => LedgerPaymentMethod::Cash,
            self::Check => LedgerPaymentMethod::Check,
            self::Transfer => LedgerPaymentMethod::Transfer,
        };
    }
}
