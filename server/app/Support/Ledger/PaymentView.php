<?php

declare(strict_types=1);

namespace App\Support\Ledger;

use App\Models\Ledger\Credit;
use App\Models\Ledger\Payment;
use App\Models\Ledger\Refund;
use App\Models\People\Person;

/**
 * A payment as read (docs/design.md PAY-5, PAY-10, PAY-13): the payment, its payer, each line it paid with
 * how much, less what a void of the line gave back of it, each refund of it with what went back, what it
 * paid beyond what was owed and what voids gave back of it, both kept as credit. What is left of it to
 * refund is worked out from these, never stored.
 */
final readonly class PaymentView
{
    /**
     * @param  Payment  $payment  The payment.
     * @param  Person  $payer  Who paid.
     * @param  list<PaidLineShare>  $paid  Each line it paid, in the order it paid them, less what a void of the line gave back of it.
     * @param  list<array{refund: Refund, amount: int}>  $refunds  Each refund of it with what it gave back, the oldest first.
     * @param  ?Credit  $leftOver  What it paid beyond what was owed, kept as credit; null for none.
     * @param  int  $givenBack  What voids of the lines it paid gave back of it as credit, in minor units.
     */
    public function __construct(
        public Payment $payment,
        public Person $payer,
        public array $paid,
        public array $refunds,
        public ?Credit $leftOver,
        public int $givenBack,
    ) {}

    /**
     * What of it is kept as credit to the payer, in minor units: what it paid beyond what was owed, and
     * what voids of the lines it paid gave back of it.
     */
    public function leftAsCredit(): int
    {
        return ($this->leftOver === null ? 0 : $this->leftOver->amount) + $this->givenBack;
    }

    /**
     * What its refunds gave back, added up.
     */
    public function refunded(): int
    {
        return array_sum(array_map(static fn (array $refund): int => $refund['amount'], $this->refunds));
    }
}
