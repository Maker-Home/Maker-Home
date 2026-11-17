<?php

declare(strict_types=1);

namespace App\Http\Resources\Memberships;

use App\Enums\Memberships\PlanChangeRefundTo;

/**
 * What a move down made now gives back, as the API gives it (docs/design.md PAY-39, PAY-41): the amount, tax
 * included, where it goes, and how much of it is refunded to the payment method that paid the present term.
 */
final readonly class PlanChangeRefund
{
    /**
     * @param  Money  $amount  What is given back, tax included: the change's credit less its charge.
     * @param  PlanChangeRefundTo  $refundTo  `paymentMethod` where any of it is refunded to the payment method that paid the present term, `credit` where all of it is left on the account as credit.
     * @param  Money  $refundAmount  What of it is refunded to the payment method that paid the present term, tax included; the rest, amount less refundAmount, is left on the account as credit. Send it back as changeMembershipPlan's refundAmount.
     */
    public function __construct(
        public Money $amount,
        public PlanChangeRefundTo $refundTo,
        public Money $refundAmount,
    ) {}
}
