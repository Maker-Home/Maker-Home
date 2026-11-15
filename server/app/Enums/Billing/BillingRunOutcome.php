<?php

declare(strict_types=1);

namespace App\Enums\Billing;

/**
 * What the billing schedule did for one payer on one day (docs/design.md PAY-6, PAY-7, PAY-33, MIG-27):
 * what fell due was invoiced and its charge ordered, invoiced and told to the payer, paid in full from
 * credit, invoiced with nothing it could charge, left out, or not invoiced at all. What an ordered charge
 * came to is the charge's own state, read when asked.
 */
enum BillingRunOutcome: string
{
    /** What fell due was invoiced, and its charge to the saved method was ordered. */
    case Charged = 'charged';

    /** What fell due was invoiced and told to the payer, who pays it by hand: it renews by invoice. */
    case Invoiced = 'invoiced';

    /** What fell due was invoiced and paid in full, from credit or at a price of nothing; nothing was charged. */
    case PaidInFull = 'paidInFull';

    /** What fell due was invoiced, and the payer has no saved method that can be charged now, so a case of a failed payment was opened. */
    case NoSavedMethod = 'noSavedMethod';

    /** Something fell due and was held, with the reason: paused, under a renewal hold, or its last term still unpaid. */
    case LeftOut = 'leftOut';

    /** What fell due could not be invoiced or charged, with the reason, and nothing was written. */
    case NotInvoiced = 'notInvoiced';
}
