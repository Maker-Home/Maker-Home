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

    /**
     * It is paid in full: nothing more is owed on it and it was not voided whole. It was paid, waived or priced
     * at nothing.
     */
    case Paid = 'paid';

    /** It was voided whole: nothing is owed on it, and what was paid of it came back to the payer as credit. */
    case Void = 'void';

    /** It gives back: a line below nothing, spent on the invoice's other lines. */
    case Credit = 'credit';
}
