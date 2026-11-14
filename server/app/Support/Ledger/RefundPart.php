<?php

declare(strict_types=1);

namespace App\Support\Ledger;

use App\Models\Ledger\InvoiceLine;

/**
 * What a refund gives back of one line (docs/design.md PAY-10, PAY-69): an amount of what the payment paid
 * of the line, tax included. The ledger splits it between the line's price and each of its taxes in the
 * shares they hold of the line's total, so the tax goes back with the amount it belonged to.
 */
final readonly class RefundPart
{
    /**
     * @param  InvoiceLine  $line  The line.
     * @param  int  $amount  What goes back of it, tax included, in minor units, above nothing.
     *
     * @throws \InvalidArgumentException When the amount is not above nothing.
     */
    public function __construct(
        public InvoiceLine $line,
        public int $amount,
    ) {
        if ($amount <= 0) {
            throw new \InvalidArgumentException('A refund gives back an amount above nothing.');
        }
    }
}
