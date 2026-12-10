<?php

declare(strict_types=1);

namespace App\Enums\Accounting;

/**
 * What a person is in the books (docs/design.md QBO-3, QBO-4): a customer, who paid, or a vendor, who was paid.
 */
enum AccountingPayeeType: string
{
    /** A customer: a person who paid, whose payments, refunds and donations post to them. */
    case Customer = 'customer';

    /** A vendor: a person paid, whose payments post to them, tracked for the 1099. */
    case Vendor = 'vendor';
}
