<?php

declare(strict_types=1);

namespace App\Enums\ReadIn;

/**
 * The types of read from a payment company that keep a mark of how far they have come (docs/design.md
 * SEC-45): the key of a row of `read_in_marks` beside its plugin.
 */
enum ReadInType: string
{
    /** The payouts it paid out, with the charges each carried (PAY-14, PAY-51). */
    case Payouts = 'payouts';

    /** The payments taken at it outside this system, such as at its own register (PAY-61). */
    case ExternalPayments = 'externalPayments';

    /** The charges and refunds it made, one by one, set beside the ledger payment by payment (PAY-14). */
    case Transactions = 'transactions';
}
