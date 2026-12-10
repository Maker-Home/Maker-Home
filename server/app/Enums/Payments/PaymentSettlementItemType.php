<?php

declare(strict_types=1);

namespace App\Enums\Payments;

/**
 * What one item of a payout is (docs/design.md INT-18): a payment it carried, a refund it took back, a
 * dispute it took back or gave back, a fee the company took apart from any one item, or any other change.
 */
enum PaymentSettlementItemType: string
{
    /** A payment the payout carried. */
    case Payment = 'payment';

    /** A refund the payout took back. */
    case Refund = 'refund';

    /** A dispute the payout took back, or held back. */
    case Dispute = 'dispute';

    /** A dispute won, or a hold released, that the payout gave back. */
    case DisputeReversal = 'disputeReversal';

    /** A fee the company took apart from any one payment, such as for paying out at once. */
    case Fee = 'fee';

    /** Any other change the company made to the payout. */
    case Adjustment = 'adjustment';
}
