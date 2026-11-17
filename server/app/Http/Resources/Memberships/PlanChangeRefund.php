<?php

declare(strict_types=1);

namespace App\Http\Resources\Memberships;

use App\Enums\Memberships\PlanChangeRefundTo;

/**
 * What a move down made now gives back, as the API gives it (docs/design.md PAY-39, PAY-41): the amount, tax
 * included, and where it goes.
 */
final readonly class PlanChangeRefund
{
    /**
     * @param  Money  $amount  What is given back, tax included: the change's credit less its charge.
     * @param  PlanChangeRefundTo  $refundTo  Refunded to the payment method that paid the present term, or left on the account as credit.
     */
    public function __construct(
        public Money $amount,
        public PlanChangeRefundTo $refundTo,
    ) {}
}
