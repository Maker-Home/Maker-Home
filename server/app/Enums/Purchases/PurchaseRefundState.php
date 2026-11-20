<?php

declare(strict_types=1);

namespace App\Enums\Purchases;

/**
 * Where the money of a purchase that could not be given is (docs/design.md PAY-24), worked out each time it
 * is asked and never stored.
 */
enum PurchaseRefundState: string
{
    /** The payment is being refunded to the payment method that paid. */
    case UnderWay = 'underWay';

    /** The payment was refunded to the payment method that paid. */
    case Refunded = 'refunded';

    /** The payment could not be refunded now, and is held as credit until an admin decides whether to refund it or let the buyer spend it. */
    case HeldAsCredit = 'heldAsCredit';

    /** An admin released the payment as credit the buyer can spend on what they buy next. */
    case ReleasedAsCredit = 'releasedAsCredit';
}
