<?php

declare(strict_types=1);

namespace App\Contracts\Pricing;

use App\Support\Ledger\DueItem;
use App\Support\Pricing\ClaimingOrder;
use App\Support\Pricing\QuoteFacts;

/**
 * What a price quote is asked to price (INT-10): the things to bill, the day it is priced
 * on, who would pay, the discount code given, if any, and the order that asks, if one does. Every rule
 * reads the same request. A caller that prices many requests at once may hand each the same facts, so what
 * is the same for them all is read once for them all and each is priced as it is alone.
 */
final readonly class PriceRequest
{
    /**
     * @param  list<DueItem>  $items  The things to bill, in the order they are to be invoiced.
     * @param  string  $date  The day the price is for, `Y-m-d` in the organization's time zone: a rate
     *                        that starts later is not in force.
     * @param  ?string  $payerPersonId  The public id of the person who would pay; null for a payer not on
     *                                  record yet, as at a public checkout.
     * @param  ?string  $code  The discount code the payer gave, as typed.
     * @param  ?ClaimingOrder  $order  The order that asks, where it may have claimed the code already: its
     *                                 own claim is not counted against the code's limits, so an order
     *                                 that claims and then prices, or prices again, is priced as before
     *                                 its claim. Null where no order asks, as for a quote.
     * @param  ?QuoteFacts  $facts  What the caller pricing many requests at once lets the rules read once for
     *                              them all; null for a request priced alone.
     */
    public function __construct(
        public array $items,
        public string $date,
        public ?string $payerPersonId = null,
        public ?string $code = null,
        public ?ClaimingOrder $order = null,
        public ?QuoteFacts $facts = null,
    ) {}
}
