<?php

declare(strict_types=1);

namespace App\Support\Ledger;

use App\Support\Memberships\Money;

/**
 * A thing to bill as the price quote priced it (docs/design.md INT-10, PAY-70): the item, each adjustment
 * of a price rule with its reason, and each tax by name. The ledger raises an invoice only from these. Its
 * price before tax and its total are worked out from its parts and never stored. Every amount is in the
 * item's currency, and a line keeps one sign: its adjustments never take its price before tax past
 * nothing to the other side, so a rule caps its own discount at the price, and each tax has the sign of
 * the price it is on, so a credit line gives its tax back (D103, PAY-69).
 */
final readonly class PricedLine
{
    /**
     * @param  DueItem  $item  What is billed.
     * @param  list<PriceAdjustment>  $adjustments  What the price rules changed, in the order they ran.
     * @param  list<LineTax>  $taxes  The taxes on it, worked out after the adjustments.
     *
     * @throws \InvalidArgumentException When an amount is in another currency, the price before tax has the
     *                                   other sign from the item's, or a tax has the other sign from the
     *                                   price before tax.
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
        $listPrice = $item->amount->amount;
        $beforeTax = $this->beforeTax()->amount;
        if (self::signsDiffer($listPrice, $beforeTax)) {
            throw new \InvalidArgumentException("The adjustments take a line of {$listPrice} to {$beforeTax}, past nothing: a rule caps its adjustment at the price.");
        }
        foreach ($taxes as $tax) {
            if (self::signsDiffer($beforeTax, $tax->amount->amount) || ($beforeTax === 0 && $tax->amount->amount !== 0)) {
                throw new \InvalidArgumentException("The tax {$tax->name} of {$tax->amount->amount} has another sign from the price it is on, {$beforeTax}.");
            }
        }
    }

    /**
     * Whether two amounts lie on opposite sides of nothing.
     *
     * @param  int  $first  An amount, in minor units.
     * @param  int  $second  Another, in minor units.
     */
    private static function signsDiffer(int $first, int $second): bool
    {
        return ($first < 0 && $second > 0) || ($first > 0 && $second < 0);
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
