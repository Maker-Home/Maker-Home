<?php

declare(strict_types=1);

namespace App\Support\Ledger;

use App\Models\Ledger\Payment;
use App\Models\People\Person;

/**
 * What a short line about a payment shows (docs/design.md ADM-13, PAY-5): the payment, who paid it, and
 * how much of it was given back, added up from its refunds as it is read, never stored.
 */
final readonly class PaymentSummary
{
    /**
     * @param  Payment  $payment  The payment.
     * @param  Person  $payer  Who paid it.
     * @param  int  $refunded  What its refunds gave back, in minor units.
     */
    public function __construct(
        public Payment $payment,
        public Person $payer,
        public int $refunded,
    ) {}

    /**
     * Whether its refunds gave the whole of it back.
     */
    public function refundedWhole(): bool
    {
        return $this->refunded >= $this->payment->amount;
    }
}
