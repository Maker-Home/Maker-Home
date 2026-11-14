<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Ledger;

use App\Http\Resources\Ledger\LedgerInvoice;
use App\Models\Ledger\Invoice;
use App\Services\Ledger\LedgerReader;

/**
 * Read one invoice (docs/design.md PAY-5, PAY-13): its lines and taxes, what paid it and what is still
 * owed, each worked out from the ledger's rows as it is read. The payer reads their own, and the adults on
 * their household's account read it too; who else may is the permission function's (PRM-15). A person
 * under 18 on the account reads none of it (D187).
 */
final readonly class ReadInvoice
{
    /**
     * @param  LedgerReader  $reader  The ledger.
     */
    public function __construct(private LedgerReader $reader) {}

    /**
     * The invoice.
     *
     * @param  Invoice  $invoiceId  The invoice the path named.
     */
    public function __invoke(Invoice $invoiceId): LedgerInvoice
    {
        return LedgerInvoice::of($this->reader->view($invoiceId));
    }
}
