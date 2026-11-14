<?php

declare(strict_types=1);

namespace App\Contracts\Pricing;

use App\Support\Ledger\DueItem;
use App\Support\Pricing\ClaimingOrder;

/**
 * What a price quote is asked to price (docs/design.md INT-10): the things to bill, the day it is priced
 * on, who would pay, the discount code given, if any, and the order that asks, if one does. Every rule
 * reads the same request.
 */
final readonly class PriceRequest
{
    /**
     * @param  list<DueItem>  $items  The things to bill, in the order they are to be invoiced.
     * @param  string  $onDay  The day the price is for, `Y-m-d` in the organization's time zone: a rate
     *                         that starts later is not yet in force.
     * @param  ?string  $payerPersonId  The public id of the person who would pay; null for a payer not yet on
     *                                  record, as at a public checkout.
     * @param  ?string  $code  The discount code the payer gave, as typed.
     * @param  ?ClaimingOrder  $order  The order that asks, where it may have claimed the code already: its
     *                                 own claim is not counted against the code's limits, so an order
     *                                 that claims and then prices, or prices again, is priced as before
     *                                 its claim. Null where no order asks, as for a quote.
     */
    public function __construct(
        public array $items,
        public string $onDay,
        public ?string $payerPersonId = null,
        public ?string $code = null,
        public ?ClaimingOrder $order = null,
    ) {}
}
