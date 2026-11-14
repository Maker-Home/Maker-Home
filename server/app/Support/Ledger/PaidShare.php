<?php

declare(strict_types=1);

namespace App\Support\Ledger;

use App\Models\Ledger\Payment;

/**
 * How much one payment paid of one invoice (docs/design.md PAY-5).
 */
final readonly class PaidShare
{
    /**
     * @param  Payment  $payment  The payment.
     * @param  int  $amount  What it paid of the invoice, less what voids of its lines gave back of it as credit, in minor units.
     */
    public function __construct(
        public Payment $payment,
        public int $amount,
    ) {}
}
