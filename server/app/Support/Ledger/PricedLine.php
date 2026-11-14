<?php

declare(strict_types=1);

namespace App\Support\Ledger;

use App\Support\Memberships\Money;

/**
 * A thing to bill as the price quote priced it (docs/design.md INT-10, PAY-70): the item, each adjustment
 * of a price rule with its reason, and each tax by name. The ledger raises an invoice only from these. Its
 * price before tax and its total are worked out from its parts and never stored. Every amount is in the
 * item's currency.
 */
final readonly class PricedLine
{
    /**
     * @param  DueItem  $item  What is billed.
     * @param  list<PriceAdjustment>  $adjustments  What the price rules changed, in the order they ran.
     * @param  list<LineTax>  $taxes  The taxes on it, worked out after the adjustments.
     *
     * @throws \InvalidArgumentException When an amount is in another currency.
     */
    public function __construct(
        public DueItem $item,
        public array $adjustments = [],
        public array $taxes = [],
    ) {
        $currency = $item->amount->currency;
        foreach ([...array_map(static fn (PriceAdjustment $adjustment): Money => $adjustment->amount, $adjustments), ...array_map(static fn (LineTax $tax): Money => $tax->amount, $taxes)] as $amount) {
            if ($amount->currency !== $currency) {
                throw new \InvalidArgumentException("A priced line is in one currency, {$currency}: {$amount->currency} is not.");
            }
        }
    }

    /**
     * The price after the adjustments and before tax: what is shown as the line's price (PAY-70).
     */
    public function beforeTax(): Money
    {
        $amount = $this->item->amount->amount;
        foreach ($this->adjustments as $adjustment) {
            $amount += $adjustment->amount->amount;
        }

        return new Money($amount, $this->item->amount->currency);
    }

    /**
     * The taxes on the line, added up.
     */
    public function tax(): Money
    {
        $amount = 0;
        foreach ($this->taxes as $tax) {
            $amount += $tax->amount->amount;
        }

        return new Money($amount, $this->item->amount->currency);
    }

    /**
     * What the line costs the payer: its price before tax and its taxes.
     */
    public function total(): Money
    {
        return new Money($this->beforeTax()->amount + $this->tax()->amount, $this->item->amount->currency);
    }
}
