<?php

declare(strict_types=1);

namespace App\Http\Resources\Ledger;

use App\Http\Resources\Memberships\Money;
use App\Models\Ledger\InvoiceLinePriceChange;
use App\Support\Contract\Example;
use App\Support\Ledger\PriceAdjustment;

/**
 * One change a price rule made to a line's price before tax, as the API gives it (PAY-17,
 * INT-10): the amount, below nothing for a discount, why, and the rule that made it.
 */
#[Example(['reason' => 'Code OPENHOUSE', 'rule' => 'Discount code'])]
final readonly class LedgerPriceChange
{
    /**
     * @param  Money  $amount  What it added to the price: below nothing for a discount.
     * @param  string  $reason  Why, for the payer.
     * @param  string  $rule  The name of the rule that made it.
     */
    public function __construct(
        public Money $amount,
        public string $reason,
        public string $rule,
    ) {}

    /**
     * The answer for a price change.
     *
     * @param  InvoiceLinePriceChange  $change  The change.
     * @param  string  $currency  The invoice's currency.
     */
    public static function of(InvoiceLinePriceChange $change, string $currency): self
    {
        return new self(new Money($change->amount, $currency), $change->reason, $change->rule);
    }

    /**
     * The answer for a change a price rule makes to a line still to be invoiced, as a quote prices it.
     *
     * @param  PriceAdjustment  $adjustment  The change.
     */
    public static function ofAdjustment(PriceAdjustment $adjustment): self
    {
        return new self(Money::of($adjustment->amount), $adjustment->reason, $adjustment->rule);
    }
}
