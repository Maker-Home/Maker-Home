<?php

declare(strict_types=1);

namespace App\Enums\Ledger;

/**
 * Where a line of an invoice stands (docs/design.md PAY-5, P6): worked out from the ledger's rows when it
 * is asked, and never stored.
 */
enum LedgerLineState: string
{
    /** Something is owed on it and nothing of it is paid. */
    case Open = 'open';

    /** Part of it is paid and the rest is still owed. */
    case PartPaid = 'partPaid';

    /** Nothing more is owed on it, and some of it was paid. */
    case Paid = 'paid';

    /** Nothing is owed on it and nothing was paid: it was voided or waived whole. */
    case Void = 'void';

    /** It gives back: a line below nothing, spent on the invoice's other lines. */
    case Credit = 'credit';
}
