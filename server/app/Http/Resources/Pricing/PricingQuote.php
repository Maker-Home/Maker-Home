<?php

declare(strict_types=1);

namespace App\Http\Resources\Pricing;

use App\Http\Resources\Memberships\Money;
use App\Support\Ledger\PricedLine;

/**
 * A price quote, as the API gives it (docs/design.md PAY-68, PAY-70): the priced lines, and the price
 * before tax, the tax and the total of them all. It holds nothing: the same ask on another day, or with
 * another code, can be answered another price.
 */
final readonly class PricingQuote
{
    /**
     * @param  list<PricingQuoteLine>  $lines  The priced lines.
     * @param  Money  $beforeTax  The lines' prices before tax, added up.
     * @param  Money  $tax  Their taxes, added up.
     * @param  Money  $total  What they cost in all.
     */
    public function __construct(
        public array $lines,
        public Money $beforeTax,
        public Money $tax,
        public Money $total,
    ) {}

    /**
     * The answer for priced lines, at least one, all in one currency.
     *
     * @param  non-empty-list<PricedLine>  $lines  The lines.
     */
    public static function of(array $lines): self
    {
        $currency = $lines[0]->item->amount->currency;
        [$beforeTax, $tax] = [0, 0];
        foreach ($lines as $line) {
            $beforeTax += $line->beforeTax()->amount;
            $tax += $line->tax()->amount;
        }

        return new self(array_map(PricingQuoteLine::of(...), $lines), new Money($beforeTax, $currency), new Money($tax, $currency), new Money($beforeTax + $tax, $currency));
    }
}
