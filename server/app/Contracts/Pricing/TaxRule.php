<?php

declare(strict_types=1);

namespace App\Contracts\Pricing;

use App\Support\Ledger\DueItem;
use App\Support\Memberships\Money;
use App\Support\Seams\RuleCalls;

/**
 * A rule inside the price quote that puts taxes on a line, after every price rule has run (docs/design.md
 * INT-10, PAY-65 to PAY-68): each tax rounded on its own to the minor unit. It reads and answers and never
 * writes. A rule that throws is a denial, and a denial stops the charge
 * ({@see RuleCalls}).
 */
interface TaxRule
{
    /**
     * The rule's name, as the log says it.
     */
    public function name(): string;

    /**
     * The rule's answer for one line.
     *
     * @param  DueItem  $item  The line.
     * @param  Money  $beforeTax  The line's price after the price rules: what is taxed.
     * @param  PriceRequest  $request  The whole request the line is part of.
     */
    public function tax(DueItem $item, Money $beforeTax, PriceRequest $request): TaxVerdict;
}
