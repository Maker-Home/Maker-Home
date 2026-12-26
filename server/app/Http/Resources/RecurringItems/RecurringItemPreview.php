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
 * What taking an item now would charge, as the API gives it (SVC-2, SVC-3, PAY-18,
 * PAY-33, PAY-70): the days of its first part of a term, up to the day before the next billing day or a
 * donation's whole first term, or none for a price paid once, its price before tax, its tax and its total, whether a charge would be ordered, how many units are free,
 * and what it would be included with (SVC-11): an included take's days end with its included term, and it
 * totals nothing and orders no charge. Then what of the payer's credit comes off the total, and what the saved
 * method would be charged for the rest (PAY-32). An assignment given without charge totals nothing and orders
 * no charge, over the days it is given. Nothing is written.
 */
#[Example(['startsOn' => '2030-05-04', 'endsOn' => '2030-05-14', 'charges' => true, 'freeUnits' => 3])]
final readonly class RecurringItemPreview
{
    /**
     * @param  ?string  $startsOn  The first day it would pay for: today; null for a price paid once.
     * @param  ?string  $endsOn  The last day it would pay for: the day before the next billing day, or the
     *                           last day of a donation's first term, or for an included take the last day
     *                           of its included term; null for a price paid once.
     * @param  Money  $priceBeforeTax  Its price after any rule and before tax.
     * @param  Money  $tax  The tax on it.
     * @param  Money  $total  What would be charged.
     * @param  bool  $charges  Whether a charge would be ordered; false where it is priced at nothing.
     * @param  ?int  $freeUnits  How many units are free to the person now: those neither retired nor held, less those the waitlist asks, or for a person offered a unit, less the other offers alone; null for an item with no numbered units.
     * @param  ?IncludedWith  $includedWith  What the take would be included with, without charge; null where it would be charged as any take.
     * @param  Money  $creditApplied  What of the payer's credit comes off what would be charged: the least of the credit they may spend now and the total; 0 where nothing would be charged.
     * @param  Money  $amountDue  What the payer's saved method would be charged: the total less the credit that comes off, which takeItem, or assignItem, is sent as expectedTotal.
     */
    public function __construct(
        #[Format(StringFormat::Date)] public ?string $startsOn,
        #[Format(StringFormat::Date)] public ?string $endsOn,
        public Money $priceBeforeTax,
        public Money $tax,
        public Money $total,
        public bool $charges,
        public ?int $freeUnits,
        public ?IncludedWith $includedWith,
        public Money $creditApplied,
        public Money $amountDue,
    ) {}

    /**
     * The answer for a price of a take, or of an assignment.
     *
     * @param  ItemTakePrice  $price  The price.
     * @param  bool  $withoutCharge  Whether an assignment gives it without charge, so it totals nothing and nothing comes off.
     */
    public static function of(ItemTakePrice $price, bool $withoutCharge = false): self
    {
        $nothing = new MoneyAmount(0, $price->line->total()->currency);
        $included = $price->includedWith !== null || $withoutCharge;

        return new self(
            $price->days?->startsOn,
            $price->days?->endsOn,
            Money::of($included ? $nothing : $price->line->beforeTax()),
            Money::of($included ? $nothing : $price->line->tax()),
            Money::of($included ? $nothing : $price->line->total()),
            ! $withoutCharge && $price->charges(),
            $price->freeUnits,
            $price->includedWith === null ? null : IncludedWith::of($price->includedWith),
            Money::of($withoutCharge ? $nothing : new MoneyAmount($price->creditApplied, $nothing->currency)),
            Money::of($withoutCharge ? $nothing : new MoneyAmount($price->amountDue(), $nothing->currency)),
        );
    }
}
