<?php

declare(strict_types=1);

namespace App\Enums\ReadIn;

/**
 * The types of difference between what the payment companies report and the ledger (docs/design.md
 * PAY-14): each difference the reconciliation names has one. Each is worked out when a report is run, and
 * none is stored.
 */
enum ReconciliationDifferenceType: string
{
    /** A charge a payout carried that is no payment here. */
    case NotOnLedger = 'notOnLedger';

    /** A payment taken through a plugin that is in no payout read so far. */
    case NotPaidOut = 'notPaidOut';

    /** A payout whose gross is not what the ledger's payments for its charges came to. */
    case AmountDiffers = 'amountDiffers';

    /** A report the payment company sent that is kept, since it matched no charge here (INT-16). */
    case ReportUnmatched = 'reportUnmatched';

    /** A report the payment company sent against a charge or a refund settled here otherwise (R646). */
    case ReportContradicts = 'reportContradicts';

    /** A plugin whose payouts are not read up to the end of the period. */
    case ReadingBehind = 'readingBehind';

    /** A payment plugin in use that reports no payouts, so nothing of it can be compared. */
    case NotReported = 'notReported';
}
