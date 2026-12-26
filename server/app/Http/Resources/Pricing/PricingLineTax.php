<?php

declare(strict_types=1);

namespace App\Http\Resources\Pricing;

use App\Http\Resources\Memberships\Money;
use App\Support\Contract\Example;
use App\Support\Ledger\LineTax;

/**
 * One tax on a priced line, as the API gives it (PAY-68): its name and rate as the tax table
 * had them on the day priced, and its amount, rounded on its own.
 */
#[Example(['name' => 'Sales tax', 'rateMillionths' => 75000])]
final readonly class PricingLineTax
{
    /**
     * @param  string  $name  The tax's name.
     * @param  int  $rateMillionths  Its rate, in millionths.
     * @param  Money  $amount  What it adds to the line.
     */
    public function __construct(
        public string $name,
        public int $rateMillionths,
        public Money $amount,
    ) {}

    /**
     * The answer for a tax on a line.
     *
     * @param  LineTax  $tax  The tax.
     */
    public static function of(LineTax $tax): self
    {
        return new self($tax->name, $tax->rateMillionths, Money::of($tax->amount));
    }
}
