<?php

declare(strict_types=1);

namespace App\Support\Pricing;

use App\Contracts\Pricing\PriceRule;
use App\Contracts\Pricing\TaxRule;

/**
 * The rules the price quote runs, in their fixed order (docs/design.md INT-10; the plan's decision 14):
 * every price rule, then every tax rule. The pricing part's service provider gives the order; a rule a
 * provider brings later is added there, never chosen at a call.
 */
final readonly class PricingRules
{
    /**
     * @param  list<PriceRule>  $priceRules  The price rules, in the order they run.
     * @param  list<TaxRule>  $taxRules  The tax rules, in the order they run, after every price rule.
     */
    public function __construct(
        public array $priceRules,
        public array $taxRules,
    ) {}
}
