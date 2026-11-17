<?php

declare(strict_types=1);

namespace App\Support\Ledger;

use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerMovementSource;
use App\Services\Ledger\LedgerPeriods;

/**
 * One amount moved into or out of one account of the money reports on one day (docs/design.md REP-1,
 * D310), as {@see LedgerPeriods} reads it: the accounts are a type of line (its price), a tax by name
 * (with the rate the line carries) and Credit. What came in is received, what went back is given back;
 * an amount that moves between accounts is received under the one and taken from what was received
 * under the other, so the movements of a period add up to its payments less its refunds.
 */
final readonly class LedgerMovement
{
    /**
     * @param  string  $day  The day it counts on, `Y-m-d` in the organization's time zone.
     * @param  string  $currency  Its currency.
     * @param  ?InvoiceLineType  $type  The type of the line whose price it is; null for a tax or Credit.
     * @param  ?string  $taxName  The tax's name, for a tax; null otherwise.
     * @param  ?int  $rateMillionths  The tax's rate as the line carries it, for a tax; null otherwise.
     * @param  int  $received  What it adds to what was received, in minor units: below nothing for an amount moved out.
     * @param  int  $givenBack  What a refund gave back of it, in minor units, nothing or more.
     * @param  LedgerMovementSource  $source  What moved it.
     * @param  int  $payerKey  The row key of the person whose money it is: who paid, whose credit, or who was refunded.
     * @param  ?int  $paymentKey  The row key of the payment it is of, where it is of one.
     * @param  ?int  $refundKey  The row key of the refund, for a refund.
     * @param  ?int  $creditKey  The row key of the credit it moved into or out of, where a row of credit names it.
     * @param  ?int  $invoiceKey  The row key of the line's invoice, for a line's price or tax.
     * @param  ?int  $lineKey  The row key of the line, for a line's price or tax.
     * @param  ?string  $taxClassKey  The key of the tax class the line keeps, for a line's price; null otherwise or for none.
     * @param  bool  $lineTaxed  Whether the line carries a tax, for a line's price.
     * @param  string  $words  What it is, for a person: the line's words, or what the credit is.
     * @param  ?int  $payoutKey  The row key of the payout of credit, for a payout.
     */
    public function __construct(
        public string $day,
        public string $currency,
        public ?InvoiceLineType $type,
        public ?string $taxName,
        public ?int $rateMillionths,
        public int $received,
        public int $givenBack,
        public LedgerMovementSource $source,
        public int $payerKey,
        public ?int $paymentKey,
        public ?int $refundKey,
        public ?int $creditKey,
        public ?int $invoiceKey,
        public ?int $lineKey,
        public ?string $taxClassKey,
        public bool $lineTaxed,
        public string $words,
        public ?int $payoutKey = null,
    ) {}

    /**
     * Whether it is of the account Credit.
     */
    public function isCredit(): bool
    {
        return $this->type === null && $this->taxName === null;
    }

    /**
     * Whether it is of a tax.
     */
    public function isTax(): bool
    {
        return $this->taxName !== null;
    }

    /**
     * What it adds to the account's net: what it adds to what was received less what was given back.
     */
    public function net(): int
    {
        return $this->received - $this->givenBack;
    }
}
