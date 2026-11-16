<?php

declare(strict_types=1);

namespace App\Support\Ledger;

use App\Models\Ledger\Payment;
use App\Models\People\Person;

/**
 * A refund to record (docs/design.md PAY-10, PAY-16, PAY-41, PAY-69): the payment it gives back of, the
 * system's own reference for it, why, who made it, what goes back of each line, and what it takes back of
 * the credit the payment left.
 */
final readonly class NewRefund
{
    /**
     * @param  Payment  $payment  The payment.
     * @param  string  $reference  The system's own reference for it, unique: a refund recorded again with
     *                             the same reference is the first one, and gives nothing back twice.
     * @param  string  $reason  Why.
     * @param  list<RefundPart>  $parts  What goes back of each line, each line once.
     * @param  ?Person  $madeBy  The admin who made it; null for the system.
     * @param  int  $fromCredit  What it takes back of the credit the payment left, in minor units: of a payment that could not be applied, its whole amount.
     *
     * @throws \InvalidArgumentException When it gives nothing back, names a line twice, takes less than nothing of credit, or has no reference.
     */
    public function __construct(
        public Payment $payment,
        public string $reference,
        public string $reason,
        public array $parts,
        public ?Person $madeBy = null,
        public int $fromCredit = 0,
    ) {
        if ($fromCredit < 0 || ($parts === [] && $fromCredit === 0)) {
            throw new \InvalidArgumentException('A refund gives back at least one line or some credit, and takes no less than nothing of credit.');
        }
        $lines = array_map(static fn (RefundPart $part): int => $part->line->id, $parts);
        if (count(array_unique($lines)) !== count($lines)) {
            throw new \InvalidArgumentException('A refund names each line once.');
        }
        if (trim($reference) === '') {
            throw new \InvalidArgumentException('A refund has a reference.');
        }
    }
}
