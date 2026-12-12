<?php

declare(strict_types=1);

namespace App\Enums\ReadIn;

/**
 * Where a sale made at a payment company outside this system was taken, as its payment plugin reports it
 * (docs/design.md PAY-61, PAY-64): the key of the column `channel` of `external_sales`. The core takes it as
 * reported and decides nothing from it but the accounts the money reports count the sale under.
 */
enum ExternalSaleChannel: string
{
    /** At the company's own register, or any other way that is not one of its invoices. */
    case Register = 'register';

    /** On one of the company's own invoices, paid there. */
    case Invoice = 'invoice';

    /**
     * Its name, as a person reads it.
     */
    public function words(): string
    {
        return match ($this) {
            self::Register => 'Register',
            self::Invoice => 'Invoice',
        };
    }
}
