<?php

declare(strict_types=1);

namespace App\Support\Ledger;

use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerMovementSource;
use App\Enums\ReadIn\ExternalSaleChannel;
use App\Services\Ledger\LedgerPeriods;
use App\Support\Memberships\Money;

/**
 * One amount moved into or out of one account of the money reports on one day (docs/design.md REP-1,
 * D310), as {@see LedgerPeriods} reads it: the accounts are a type of line (its price), a tax by name
 * (with the rate the line carries) and Credit. What came in is received, what went back is given back;
 * an amount that moves between accounts is received under the one and taken from what was received
 * under the other, so the movements of a period add up to its payments less its refunds.
 *
 * A sale read in from a payment company outside this system (PAY-61, PAY-63), at its register or on one of
 * its invoices (PAY-64), and what was given back of it, is counted beside the ledger's rows, never as one of
 * them: its source says so ({@see isOutside()}), and its channel where it was taken. Its
 * price has no type, its tax no name and no rate, since the company reports a sum and neither, and its
 * donation has the type Donation; it names the sale, or the sale's refund, and no payment, invoice or line,
 * and its payer is the member the sale belongs to, or nobody.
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
     * @param  int  $givenBack  What a refund gave back of it, in minor units, nothing or more; below nothing
     *                          only for the price of a sale read in, where a later read found more of its
     *                          tax or donation given back than of its amount, so less of the price.
     * @param  LedgerMovementSource  $source  What moved it.
     * @param  ?int  $payerKey  The row key of the person whose money it is: who paid, whose credit, or who was
     *                          refunded; for a sale read in, the member it belongs to, or null for nobody.
     * @param  ?int  $paymentKey  The row key of the payment it is of, where it is of one.
     * @param  ?int  $refundKey  The row key of the refund, for a refund.
     * @param  ?int  $creditKey  The row key of the credit it moved into or out of, where a row of credit names it.
     * @param  ?int  $invoiceKey  The row key of the line's invoice, for a line's price or tax.
     * @param  ?int  $lineKey  The row key of the line, for a line's price or tax.
     * @param  ?string  $taxClassKey  The key of the tax class the line keeps, for a line's price; null otherwise or for none.
     * @param  bool  $lineTaxed  Whether the line carries a tax, for a line's price.
     * @param  string  $words  What it is, for a person: the line's words, or what the credit is.
     * @param  ?int  $payoutKey  The row key of the payout of credit, for a payout.
     * @param  ?int  $externalSaleKey  The row key of the sale read in, for a sale or what was given back of one.
     * @param  ?int  $externalSaleRefundKey  The row key of what was given back of a sale read in, for that.
     * @param  bool  $externalTax  Whether it is the tax of a sale read in, or of what was given back of one.
     * @param  ?ExternalSaleChannel  $externalChannel  Where the sale read in was taken, for a sale or what was
     *                                                 given back of one; null for an amount of the ledger.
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
        public ?int $payerKey,
        public ?int $paymentKey,
        public ?int $refundKey,
        public ?int $creditKey,
        public ?int $invoiceKey,
        public ?int $lineKey,
        public ?string $taxClassKey,
        public bool $lineTaxed,
        public string $words,
        public ?int $payoutKey = null,
        public ?int $externalSaleKey = null,
        public ?int $externalSaleRefundKey = null,
        public bool $externalTax = false,
        public ?ExternalSaleChannel $externalChannel = null,
    ) {}

    /**
     * Whether it is of a sale read in that was paid on one of the payment company's own invoices, or of
     * what was given back of one.
     */
    public function isOutsideInvoice(): bool
    {
        return $this->isOutside() && $this->externalChannel === ExternalSaleChannel::Invoice;
    }

    /**
     * Whether it is of a sale read in, or of what was given back of one, and not of a row of the ledger.
     */
    public function isOutside(): bool
    {
        return $this->source->isOutside();
    }

    /**
     * Whether it is of the account Credit.
     */
    public function isCredit(): bool
    {
        return $this->type === null && $this->taxName === null && ! $this->isOutside();
    }

    /**
     * Whether it is of a tax: one by name, or the tax of a sale read in.
     */
    public function isTax(): bool
    {
        return $this->taxName !== null || $this->externalTax;
    }

    /**
     * What it adds to what was received, as an amount of its currency.
     */
    public function amountReceived(): Money
    {
        return new Money($this->received, $this->currency);
    }

    /**
     * What a refund gave back of it, as an amount of its currency.
     */
    public function amountGivenBack(): Money
    {
        return new Money($this->givenBack, $this->currency);
    }

    /**
     * What it adds to the account's net: what it adds to what was received less what was given back.
     */
    public function net(): Money
    {
        return $this->amountReceived()->minus($this->amountGivenBack());
    }
}
