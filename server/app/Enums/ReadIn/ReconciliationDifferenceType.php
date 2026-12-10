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
    /** A charge a payout carried, or a charge or refund a payment company listed, that is not on the ledger. */
    case NotOnLedger = 'notOnLedger';

    /** A payment taken through a plugin that is in no payout read so far. */
    case NotPaidOut = 'notPaidOut';

    /** A payment or a refund at a payment company that lists its charges and refunds, which its list read so far does not hold. */
    case NotListed = 'notListed';

    /** A listed charge and a payment the import brought with no ID of the company, matched by amount and day alone. */
    case MatchedByAmount = 'matchedByAmount';

    /** A payout whose gross is not what the ledger's payments for its charges came to, or a listed charge or refund whose amount is not the ledger's. */
    case AmountDiffers = 'amountDiffers';

    /** A report the payment company sent that is kept, since it matched no charge here (INT-16). */
    case ReportUnmatched = 'reportUnmatched';

    /** A report the payment company sent against a charge or a refund settled here otherwise (R646). */
    case ReportContradicts = 'reportContradicts';

    /** A plugin whose payouts, or whose listed charges and refunds, are not read up to the end of the period. */
    case ReadingBehind = 'readingBehind';

    /** A payment plugin in use that reports neither payouts nor its charges and refunds, so nothing of it can be compared. */
    case NotReported = 'notReported';

    /**
     * A payment or refund of a payment company whose sales the accounting plugin does not post, on the ledger
     * in the period, that the company's own connection to the books wrote in its clearing account matching
     * neither by its reference and amount nor by its day and amount (QBO-9).
     */
    case NotInBooks = 'notInBooks';

    /**
     * An entry the company's own connection wrote in its clearing account in the books in the period that
     * matches no payment or refund here (QBO-9).
     */
    case InBooksNotOnLedger = 'inBooksNotOnLedger';
}
