<?php

declare(strict_types=1);

namespace App\Support\Ledger;

use App\Models\Ledger\Credit;
use App\Models\Ledger\Payment;
use App\Models\Ledger\PaymentVoid;
use App\Models\Ledger\Refund;
use App\Models\People\Person;
use App\Support\PublicId;

/**
 * A payment as read (PAY-5, PAY-10, PAY-13): the payment, its payer, each line it paid with
 * how much, less what a void of the line gave back of it, each refund of it with what went back, what it
 * paid beyond what was owed and what voids gave back of it, both kept as credit, what refunds took back of
 * that credit, what of it awaits a decision, and its void, after which it paid no line and left no credit.
 * What is left of it to refund is worked out from these, never stored.
 */
final readonly class PaymentView
{
    /**
     * @param  Payment  $payment  The payment.
     * @param  Person  $payer  Who paid.
     * @param  string  $payerLegalName  The payer's legal name as it was when the payment was recorded (MEM-13).
     * @param  list<PaidLineShare>  $paid  Each line it paid, in the order it paid them, less what a void of the line gave back of it.
     * @param  list<array{refund: Refund, amount: int, disputeId: ?PublicId}>  $refunds  Each refund of it with what it gave back in all and the dispute it answers, the oldest first.
     * @param  ?Credit  $leftOver  What it paid beyond what was owed, kept as credit; null for none.
     * @param  int  $givenBack  What voids of the lines it paid gave back of it as credit, in minor units.
     * @param  int  $takenBack  What refunds of it took back of the credit it left, in minor units.
     * @param  int  $awaiting  What of the credit it left awaits the treasurer's decision, in minor units: nothing once released or refunded.
     * @param  ?PaymentVoid  $void  Its void; null where it stands.
     */
    public function __construct(
        public Payment $payment,
        public Person $payer,
        public string $payerLegalName,
        public array $paid,
        public array $refunds,
        public ?Credit $leftOver,
        public int $givenBack,
        public int $takenBack,
        public int $awaiting,
        public ?PaymentVoid $void = null,
    ) {}

    /**
     * What of it is kept as credit to the payer, in minor units: what it paid beyond what was owed, and
     * what voids of the lines it paid gave back of it, less what refunds of it took back of either; nothing
     * once it is voided.
     */
    public function leftAsCredit(): int
    {
        if ($this->void !== null) {
            return 0;
        }

        return ($this->leftOver === null ? 0 : $this->leftOver->amount) + $this->givenBack - $this->takenBack;
    }

    /**
     * What its refunds gave back, added up.
     */
    public function refunded(): int
    {
        return array_sum(array_map(static fn (array $refund): int => $refund['amount'], $this->refunds));
    }
}
