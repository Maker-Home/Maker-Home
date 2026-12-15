<?php

declare(strict_types=1);

namespace App\Enums\Ledger;

/**
 * Where an invoice came from (docs/design.md PAY-5, PAY-19, PAY-33): what raised it, which a list of
 * invoices can be kept to. What each of its lines is for is the line's own type.
 */
enum LedgerInvoiceType: string
{
    /** Raised by the billing schedule for what fell due on a billing day (PAY-6, PAY-33). */
    case Renewal = 'renewal';

    /** Raised when a person joined (MEM-4). */
    case Joining = 'joining';

    /** Raised for a purchase paid at a checkout (PAY-2). */
    case Checkout = 'checkout';

    /** Raised when a plan or a service changed part way through a term (PAY-38, PAY-42). */
    case PlanChange = 'planChange';

    /** Raised by an admin by hand, for a stated reason (PAY-19). */
    case ByHand = 'byHand';

    /** Raised when a person registered for a session that has a price (EVT-3). */
    case Registration = 'registration';
}
