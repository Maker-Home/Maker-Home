<?php

declare(strict_types=1);

namespace App\Enums\Ledger;

/**
 * Where an invoice stands (docs/design.md PAY-5, P6): worked out from its lines when it is asked, and
 * never stored.
 */
enum LedgerInvoiceState: string
{
    /** Something is owed on it and nothing of it is paid. */
    case Open = 'open';

    /** Part of it is paid and the rest is still owed. */
    case PartPaid = 'partPaid';

    /** Nothing more is owed on it, and some of it was paid. */
    case Paid = 'paid';

    /** Nothing is owed on it and nothing was paid: every line was voided or waived whole, or it charged nothing. */
    case Void = 'void';
}
