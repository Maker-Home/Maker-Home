<?php

declare(strict_types=1);

namespace App\Enums\Ledger;

use App\Services\Ledger\LedgerPeriods;

/**
 * What moved money between the accounts of the money reports on a day (docs/design.md REP-1, D310), as
 * {@see LedgerPeriods} reads it from the ledger's rows. A payment brings money in, and a refund and a
 * payout of credit take it out; every other source moves money from one account to another and adds
 * nothing up of its own.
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
}
