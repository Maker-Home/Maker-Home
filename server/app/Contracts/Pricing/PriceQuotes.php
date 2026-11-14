<?php

declare(strict_types=1);

namespace App\Contracts\Pricing;

use App\Support\Ledger\PricedLine;
use App\Support\Refusal;

/**
 * The price quote (docs/design.md INT-10, PAY-70, D103): the one place a thing to bill is
 * priced. It runs every price rule in a fixed order and then every tax rule, and nothing is invoiced that
 * it did not price. It reads and writes nothing: a code's use is claimed by whoever orders the charge.
 *
 * Until the pricing part binds its own, the default refuses every quote with `priceUnavailable`, so
 * nothing can be charged at a price nobody worked out.
 */
interface PriceQuotes
{
    /**
     * Price the things to bill.
     *
     * @param  PriceRequest  $request  What to price.
     * @return list<PricedLine>|Refusal One priced line for each item, in the request's order. Refused with
     *                                  `priceUnavailable` where a rule denied or failed, `codeRefused` where
     *                                  the code is unknown, used up or not for this payer, and
     *                                  `currencyRefused` where an item is in another currency.
     */
    public function quote(PriceRequest $request): array|Refusal;
}
