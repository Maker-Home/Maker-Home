<?php

declare(strict_types=1);

namespace App\Http\Resources\Ledger;

use App\Http\Resources\Memberships\Money;
use App\Models\Ledger\InvoiceLineTax;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * One tax on a line of an invoice, as the API gives it (PAY-66, PAY-68): its name and rate
 * as the tax table had them when the line was priced, and its amount, rounded on its own.
 */
#[Example(['id' => 'Bs5kD8tL', 'name' => 'Sales tax', 'rateMillionths' => 75000])]
final readonly class LedgerLineTax
{
    /**
     * @param  PublicId  $id  The tax's id on the line.
     * @param  string  $name  The tax's name.
     * @param  int  $rateMillionths  Its rate, a whole count of millionths: 7.5% is 75000.
     * @param  Money  $amount  What it adds to the line, below nothing on a line that gives back.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public int $rateMillionths,
        public Money $amount,
    ) {}

    /**
     * The answer for a tax.
     *
     * @param  InvoiceLineTax  $tax  The tax.
     * @param  string  $currency  The invoice's currency.
     */
    public static function of(InvoiceLineTax $tax, string $currency): self
    {
        return new self($tax->publicId(), $tax->name, $tax->rate_millionths, new Money($tax->amount, $currency));
    }
}
