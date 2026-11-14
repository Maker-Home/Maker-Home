<?php

declare(strict_types=1);

namespace App\Support\Ledger;

use App\Models\Ledger\Payment;
use App\Models\People\Person;

/**
 * A refund to record (docs/design.md PAY-10, PAY-16, PAY-69): the payment it gives back of, the system's
 * own reference for it, why, who made it, and what goes back of each line.
 */
final readonly class NewRefund
{
    /**
     * @param  Payment  $payment  The payment.
     * @param  string  $reference  The system's own reference for it, unique: a refund recorded again with
     *                             the same reference is the first one, and gives nothing back twice.
     * @param  string  $reason  Why.
     * @param  list<RefundPart>  $parts  What goes back of each line; at least one, each line once.
     * @param  ?Person  $madeBy  The admin who made it; null for the system.
     *
     * @throws \InvalidArgumentException When it gives nothing back, names a line twice, or has no reference.
     */
    public function __construct(
        public Payment $payment,
        public string $reference,
        public string $reason,
        public array $parts,
        public ?Person $madeBy = null,
    ) {
        if ($parts === []) {
            throw new \InvalidArgumentException('A refund gives back at least one line.');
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
