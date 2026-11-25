<?php

declare(strict_types=1);

namespace App\Contracts\Ledger;

use App\Models\Ledger\InvoiceLine;
use App\Services\Ledger\Ledger;

/**
 * Which lines may be paid here now (docs/design.md PAY-29, MIG-14): a line that charges something, of an
 * invoice in the currency the organization charges in, not billed by another system, and for a term that
 * has not ended. Every payer of an older line asks it: the credit spent before a charge, and the ledger's
 * writer ({@see Ledger}) when it spends credit just released. The part that charges answers it, so the
 * ledger needs nothing else of charging.
 */
interface PayableLines
{
    /**
     * The lines of those given that may be paid here now, in their order.
     *
     * @param  list<InvoiceLine>  $lines  The lines.
     * @return list<InvoiceLine>
     */
    public function payableAmong(array $lines): array;
}
