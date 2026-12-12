<?php

declare(strict_types=1);

namespace App\Enums\Ledger;

use App\Services\Ledger\LedgerPeriods;

/**
 * What moved money between the accounts of the money reports on a day (docs/design.md REP-1, D310), as
 * {@see LedgerPeriods} reads it from the ledger's rows and from the sales read in beside them. A payment
 * and a sale read in bring money in, and a refund, a payout of credit and what was given back of a sale
 * take it out; every other source moves money from one account to another and adds nothing up of its own.
 */
enum LedgerMovementSource: string
{
    /** A payment received: what it paid of each line, and what it paid of none as credit. */
    case Payment = 'payment';

    /** Credit spent on a line: from the credit to the line. */
    case CreditSpent = 'creditSpent';

    /** A line that gives back spent on another line of its invoice: from the one to the other. */
    case LineSpent = 'lineSpent';

    /** What a line that gives back left as credit: from the line to the credit. */
    case LineLeftCredit = 'lineLeftCredit';

    /** What a void of a line gave back as credit: from the line to the credit. */
    case VoidGivenBack = 'voidGivenBack';

    /** A refund given back: of lines, of credit, and what neither could take. */
    case Refund = 'refund';

    /** Credit paid out to its payer, as a refund of the credit, on the day the payout was confirmed (PAY-41). */
    case CreditPayout = 'creditPayout';

    /**
     * A sale taken at a payment company's own register and read in (PAY-61, PAY-63): its price, its tax
     * and its donation, received on the day it was taken. It is kept beside the ledger and is no payment
     * of it.
     */
    case ExternalSale = 'externalSale';

    /** What was given back of a sale read in: its price, its tax and its donation, on the day it went back. */
    case ExternalSaleRefund = 'externalSaleRefund';

    /**
     * Whether it is of a sale read in, or of what was given back of one, and not of a row of the ledger.
     */
    public function isOutside(): bool
    {
        return $this === self::ExternalSale || $this === self::ExternalSaleRefund;
    }
}
