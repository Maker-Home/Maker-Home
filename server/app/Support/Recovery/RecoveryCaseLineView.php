<?php

declare(strict_types=1);

namespace App\Support\Recovery;

use App\Models\Ledger\InvoiceLine;

/**
 * One line of a case of a failed payment as it stands now (docs/design.md PAY-22): the line, the public id
 * of its invoice, and what it still owes.
 */
final readonly class RecoveryCaseLineView
{
    /**
     * @param  InvoiceLine  $line  The line.
     * @param  string  $invoiceId  The public id of its invoice.
     * @param  int  $owed  What it still owes, in minor units.
     */
    public function __construct(
        public InvoiceLine $line,
        public string $invoiceId,
        public int $owed,
    ) {}
}
