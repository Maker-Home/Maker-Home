<?php

declare(strict_types=1);

namespace App\Http\Resources\BillingSwitch;

use App\Enums\Ledger\LedgerInvoiceState;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * The first renewal invoice raised here for a membership after it was switched to this system
 * (MIG-16, MIG-17): what an admin watches through the first charges.
 */
#[Example(['invoiceId' => 'Zr2gY6nB', 'dueOn' => '2030-06-15', 'state' => 'open'])]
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
