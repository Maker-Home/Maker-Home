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

    /** Nothing more is owed on it, and at least one of its lines is paid in full: paid, waived or priced at nothing. */
    case Paid = 'paid';

    /** Nothing is owed on it and none of its lines is paid in full: every line that charges was voided whole. */
    case Void = 'void';
}
