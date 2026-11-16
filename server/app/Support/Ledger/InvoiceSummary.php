<?php

declare(strict_types=1);

namespace App\Support\Ledger;

use App\Enums\Ledger\LedgerInvoiceState;
use App\Models\People\Person;

/**
 * What a short line about an invoice shows (docs/design.md ADM-13, PAY-5): who pays it now, what it comes
 * to, what is still owed, when it was raised and where it stands, each worked out from the ledger's rows
 * as it is read, never stored.
 */
final readonly class InvoiceSummary
{
    /**
     * @param  string  $publicId  The invoice's id.
     * @param  Person  $payer  Who pays it now ({@see PresentPayer}).
     * @param  string  $currency  The ISO 4217 code every amount of it is in.
     * @param  int  $total  What its lines come to with tax, in minor units.
     * @param  int  $owed  What is still owed on it, in minor units.
     * @param  \DateTimeImmutable  $raisedAt  When it was raised.
     * @param  LedgerInvoiceState  $state  Where it stands.
     */
    public function __construct(
        public string $publicId,
        public Person $payer,
        public string $currency,
        public int $total,
        public int $owed,
        public \DateTimeImmutable $raisedAt,
        public LedgerInvoiceState $state,
    ) {}
}
