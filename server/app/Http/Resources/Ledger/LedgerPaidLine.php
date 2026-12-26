<?php

declare(strict_types=1);

namespace App\Http\Resources\Ledger;

use App\Enums\Ledger\InvoiceLineType;
use App\Http\Resources\Memberships\Money;
use App\Models\Ledger\InvoiceLineTax;
use App\Support\Contract\Example;
use App\Support\Ledger\LedgerReferences;
use App\Support\Ledger\PaidLineShare;
use App\Support\PublicId;

/**
 * One line a payment paid, as its receipt shows it (PAY-13, PAY-68): the invoice and the
 * line, its type, what the line says, how much the payment paid of it, tax included, and the line's taxes by name.
 */
#[Example(['invoiceId' => 'Zr2gY6nB', 'invoiceReference' => 'INV-ZR2GY6', 'lineId' => 'Ug3wK7bN', 'type' => 'membershipTerm', 'words' => 'Individual membership, one month'])]
final readonly class LedgerPaidLine
{
    /**
     * @param  PublicId  $invoiceId  The invoice's id.
     * @param  string  $invoiceReference  The invoice's short reference.
     * @param  PublicId  $lineId  The line's id.
     * @param  InvoiceLineType  $type  What type of line it is.
     * @param  string  $words  What the line says.
     * @param  Money  $amount  What the payment paid of it, tax included.
     * @param  list<LedgerLineTax>  $taxes  The line's taxes, as it was priced.
     */
    public function __construct(
        public PublicId $invoiceId,
        public string $invoiceReference,
        public PublicId $lineId,
        public InvoiceLineType $type,
        public string $words,
        public Money $amount,
        public array $taxes,
    ) {}

    /**
     * The answer for what a payment paid of a line.
     *
     * @param  PaidLineShare  $share  The share.
     */
    public static function of(PaidLineShare $share): self
    {
        $currency = $share->invoice->currency;

        return new self(
            $share->invoice->publicId(),
            LedgerReferences::of($share->invoice->public_id),
            $share->line->publicId(),
            $share->line->type,
            $share->line->words,
            new Money($share->amount, $currency),
            array_map(static fn (InvoiceLineTax $tax): LedgerLineTax => LedgerLineTax::of($tax, $currency), $share->taxes),
        );
    }
}
