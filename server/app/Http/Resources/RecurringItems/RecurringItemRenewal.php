<?php

declare(strict_types=1);

namespace App\Http\Resources\RecurringItems;

use App\Enums\Contract\StringFormat;
use App\Http\Resources\Items\IncludedWith;
use App\Http\Resources\Memberships\Money;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Items\ItemTakePrice;
use App\Support\Memberships\Money as MoneyAmount;

/**
 * What renewing a recurring item now would charge the caller, as the API gives it (SVC-4,
 * SVC-11, PAY-33): the days it would pay for, from today to the day before its next billing day, what
 * would be charged for them, whether a charge would be ordered, and what it would be included with where
 * its holder has room under an item's included units, when its days end with the included term and it
 * totals nothing; and what of the payer's credit comes off it, with what the saved method would be charged
 * for the rest (PAY-32). Nothing is written.
 */
#[Example(['startsOn' => '2030-05-04', 'endsOn' => '2030-05-14', 'charges' => true])]
final readonly class RecurringItemRenewal
{
    /**
     * @param  string  $startsOn  The first day it would pay for: today.
     * @param  string  $endsOn  The last day it would pay for: the day before its next billing day, or for
     *                          an included renewal the last day of its included term.
     * @param  Money  $total  What would be charged, tax included.
     * @param  bool  $charges  Whether a charge would be ordered; false where it is included or priced at nothing.
     * @param  ?IncludedWith  $includedWith  What it would be included with, without charge; null where it would be charged.
     * @param  Money  $creditApplied  What of the payer's credit comes off what would be charged: the least of the credit they may spend now and the total; 0 where nothing would be charged.
     * @param  Money  $amountDue  What the payer's saved method would be charged: the total less the credit that comes off, which renewRecurringItem is sent as expectedTotal.
     */
    public function __construct(
        #[Format(StringFormat::Date)] public string $startsOn,
        #[Format(StringFormat::Date)] public string $endsOn,
        public Money $total,
        public bool $charges,
        public ?IncludedWith $includedWith,
        public Money $creditApplied,
        public Money $amountDue,
    ) {}

    /**
     * The answer for the price of a renewal.
     *
     * @param  ItemTakePrice  $price  The price, of a renewal, which always pays for days.
     *
     * @throws \LogicException For a price that pays for no days, which a renewal never is.
     */
    public static function of(ItemTakePrice $price): self
    {
        $days = $price->days ?? throw new \LogicException('A renewal pays for days.');
        $included = $price->includedWith !== null;

        return new self(
            $days->startsOn,
            $days->lastDay(),
            Money::of($included ? new MoneyAmount(0, $price->line->total()->currency) : $price->line->total()),
            $price->charges(),
            $price->includedWith === null ? null : IncludedWith::of($price->includedWith),
            Money::of(new MoneyAmount($price->creditApplied, $price->line->total()->currency)),
            Money::of(new MoneyAmount($price->amountDue(), $price->line->total()->currency)),
        );
    }
}
