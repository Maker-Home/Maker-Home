<?php

declare(strict_types=1);

namespace App\Enums\Ledger;

use App\Contracts\Includes\RecordIncludeName;

/**
 * The includes of the read of a payment (API-25, PAY-5, PAY-10): what a caller may ask for by name in
 * `include`, answered beside it under `included`.
 *
 * Each is the first page of a list that has an operation of its own, which goes on from the page's `nextCursor`.
 */
enum PaymentInclude: string implements RecordIncludeName
{
    /** Each line it paid, in the order it paid them, less what a void of the line gave back of it as credit: the receipt, 50 to a page, as listPaymentPaidLines lists them. */
    case PaidLines = 'paidLines';

    /** Each refund of it, the oldest first, ten to a page, as listPaymentRefunds lists them. */
    case Refunds = 'refunds';

    /** Each order to refund it that is not settled yet, the newest first, ten to a page, as listRefundOrders lists them kept to the payment and to the states `awaitingConfirmation,ordered,sending,pending`. */
    case OpenRefundOrders = 'openRefundOrders';

    /**
     * The read of a payment.
     */
    #[\Override]
    public static function read(): string
    {
        return 'readPayment';
    }
}
