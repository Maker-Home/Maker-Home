<?php

declare(strict_types=1);

namespace App\Contracts\Ledger;

use App\Models\Ledger\InvoiceLine;
use App\Services\Ledger\Ledger;

/**
 * Whether a charge on its way at a payment company pays a line, which the ledger's writer asks before it
 * voids an invoice whole (docs/design.md PAY-5, PAY-40): a charge ordered, being sent or waiting on the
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
    public function paysAnyOf(array $lines): bool;
}
