<?php

declare(strict_types=1);

namespace App\Contracts\Pricing;

use App\Support\Ledger\DueItem;
use App\Support\Seams\RuleCalls;

/**
 * A rule inside the price quote that changes a line's price before tax (docs/design.md INT-10, PAY-17): a
 * discount code, an offer. It reads and answers and never writes: claiming a code's use is the ordering's
 * work, not the rule's. A rule that throws is a denial, and a denial stops the charge
 * ({@see RuleCalls}).
 */
interface PriceRule
{
    /**
     * The rule's name, as an adjustment it makes names it and the log says it.
     */
    public function name(): string;

    /**
     * The rule's answer for one line.
     *
     * @param  DueItem  $item  The line, at its list price.
     * @param  PriceRequest  $request  The whole request the line is part of.
     */
    public function adjust(DueItem $item, PriceRequest $request): PriceVerdict;
}
