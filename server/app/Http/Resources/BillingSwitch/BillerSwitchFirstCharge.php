<?php

declare(strict_types=1);

namespace App\Http\Resources\BillingSwitch;

use App\Enums\Ledger\LedgerInvoiceState;
use App\Support\PublicId;

/**
 * The first renewal invoice raised here for a membership after it was switched to this system
 * (docs/design.md MIG-16, MIG-17): what an admin watches through the first charges.
 */
final readonly class BillerSwitchFirstCharge
{
    /**
     * @param  PublicId  $invoiceId  The invoice.
     * @param  string  $dueOn  The day it is due, `Y-m-d` in the organization's time zone.
     * @param  LedgerInvoiceState  $state  Where it stands now.
     */
    public function __construct(
        public PublicId $invoiceId,
        public string $dueOn,
        public LedgerInvoiceState $state,
    ) {}
}
