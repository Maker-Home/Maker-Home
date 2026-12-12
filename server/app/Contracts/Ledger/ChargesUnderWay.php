<?php

declare(strict_types=1);

namespace App\Contracts\Ledger;

use App\Models\Ledger\InvoiceLine;
use App\Services\Ledger\Ledger;

/**
 * Whether a charge on its way at a payment company pays a line, which the ledger's writer asks before it
 * voids an invoice whole, and whether a charge was ordered for a line (docs/design.md PAY-5, PAY-40, MEM-2): a charge ordered, being sent or waiting on the
 * company may still take the money, so what it pays is not voided under it. The part that charges answers
 * it, read under the payer's ledger lock that its own writes take ({@see Ledger::payerLock()}).
 */
interface ChargesUnderWay
{
    /**
     * Whether a charge not yet settled pays any of the lines.
     *
     * @param  list<InvoiceLine>  $lines  The lines.
     */
    public function hasChargeForAny(array $lines): bool;

    /**
     * Whether a charge, by its public id, is of a payer and pays a line: what the ledger's writer asks of a
     * payment recorded for a charge, whose lines were checked as the payer's when it was ordered, so money
     * a charge took is recorded for its payer after the line's invoice passed to another (MEM-2).
     *
     * @param  string  $chargeId  The charge's public id, which its payment takes as its reference.
     * @param  int  $payerKey  The payer's row key.
     * @param  InvoiceLine  $line  The line.
     */
    public function isOrderedFor(string $chargeId, int $payerKey, InvoiceLine $line): bool;
}
