<?php

declare(strict_types=1);

namespace App\Http\Resources\Pricing;

use App\Enums\Ledger\InvoiceLineType;
use App\Http\Resources\Memberships\Money;
use App\Support\Contract\Example;
use App\Support\Ledger\PricedLine;

/**
 * One priced line of a price quote, as the API gives it (PAY-68, PAY-70): what it is, its
 * list price, what the rules took off, its price before tax, which is the price shown, its taxes by name
 * and its total.
 */
#[Example(['type' => 'membershipTerm', 'forId' => 'Pm3xR7cV', 'words' => 'Individual membership, one month'])]
final readonly class PricingQuoteLine
{
    /**
     * @param  InvoiceLineType  $type  The type of line it would be.
     * @param  string  $forId  The id of what it is for.
     * @param  string  $words  What the line says.
     * @param  Money  $listPrice  Its price before any rule.
     * @param  list<PricingAdjustment>  $adjustments  What the price rules changed, in the order they ran.
     * @param  Money  $beforeTax  Its price after the adjustments and before tax.
     * @param  list<PricingLineTax>  $taxes  Its taxes.
     * @param  Money  $total  What it costs: its price before tax and its taxes.
     */
    public function __construct(
        public InvoiceLineType $type,
        public string $forId,
        public string $words,
        public Money $listPrice,
        public array $adjustments,
        public Money $beforeTax,
        public array $taxes,
        public Money $total,
    ) {}

    /**
     * The answer for a priced line.
     *
     * @param  PricedLine  $line  The line.
     */
    public static function of(PricedLine $line): self
    {
        return new self(
            $line->item->type,
            $line->item->forId,
            $line->item->words,
            Money::of($line->item->amount),
            array_map(PricingAdjustment::of(...), $line->adjustments),
            Money::of($line->beforeTax()),
            array_map(PricingLineTax::of(...), $line->taxes),
            Money::of($line->total()),
        );
    }
}
