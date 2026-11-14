<?php

declare(strict_types=1);

namespace App\Support\Ledger;

use App\Models\Ledger\Credit;
use App\Models\Ledger\Payment;
use App\Models\Ledger\Refund;
use App\Models\People\Person;

/**
 * A payment as read (docs/design.md PAY-5, PAY-10, PAY-13): the payment, its payer, each line it paid with
 * how much, each refund of it with what went back, and what it paid beyond what was owed, kept as credit.
 * What is left of it to refund is worked out from these, never stored.
 */
final readonly class PaymentView
{
    /**
     * @param  Payment  $payment  The payment.
     * @param  Person  $payer  Who paid.
     * @param  list<PaidLineShare>  $paid  Each line it paid, in the order it paid them.
     * @param  list<array{refund: Refund, amount: int}>  $refunds  Each refund of it with what it gave back, the oldest first.
     * @param  ?Credit  $leftOver  What it paid beyond what was owed, kept as credit; null for none.
     */
    public function __construct(
        public Payment $payment,
        public Person $payer,
        public array $paid,
        public array $refunds,
        public ?Credit $leftOver,
    ) {}

    /**
     * What its refunds gave back, added up.
     */
    public function refunded(): int
    {
        return array_sum(array_map(static fn (array $refund): int => $refund['amount'], $this->refunds));
    }
}
