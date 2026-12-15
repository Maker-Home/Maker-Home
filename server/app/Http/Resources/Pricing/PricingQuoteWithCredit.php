<?php

declare(strict_types=1);

namespace App\Http\Resources\Pricing;

use App\Http\Resources\Memberships\Money;
use App\Support\Memberships\Money as MoneyValue;

/**
 * A price quote asked alone, as the API gives it (docs/design.md PAY-68, PAY-70, PAY-32): the priced lines,
 * the price before tax, the tax and the total of them all, as {@see PricingQuote} gives them, and then what
 * of the caller's credit would come off the total and what their saved method would be charged for the
 * rest. A caller signed in as nobody has no credit. It holds nothing: the same ask on another day, with
 * another code, or once the credit has changed, can be answered another price.
 */
final readonly class PricingQuoteWithCredit
{
    /**
     * @param  list<PricingQuoteLine>  $lines  The priced lines.
     * @param  Money  $beforeTax  The lines' prices before tax, added up.
     * @param  Money  $tax  Their taxes, added up.
     * @param  Money  $total  What they cost in all.
     * @param  Money  $creditApplied  What of the caller's credit would come off the total: the least of the credit they may spend now and the total; 0 for a caller signed in as nobody.
     * @param  Money  $amountDue  What the caller's saved method would be charged: the total less the credit that comes off, which registerForSession is sent as expectedTotal.
     */
    public function __construct(
        public array $lines,
        public Money $beforeTax,
        public Money $tax,
        public Money $total,
        public Money $creditApplied,
        public Money $amountDue,
    ) {}

    /**
     * The answer for a quote, with what of the caller's credit comes off it.
     *
     * @param  PricingQuote  $quote  The quote.
     * @param  int  $credit  What of the caller's credit comes off its total, in minor units.
     */
    public static function of(PricingQuote $quote, int $credit): self
    {
        $currency = $quote->total->currency;
        $applied = new MoneyValue($credit, $currency);

        return new self($quote->lines, $quote->beforeTax, $quote->tax, $quote->total, Money::of($applied), Money::of(new MoneyValue($quote->total->amount, $currency)->minus($applied)));
    }
}
