<?php

declare(strict_types=1);

namespace App\Http\Resources\ServiceHoldings;

use App\Enums\Contract\StringFormat;
use App\Http\Resources\Memberships\Money;
use App\Support\Contract\Format;
use App\Support\Services\ServiceTakePrice;

/**
 * What taking an extra service now would charge, as the API gives it (docs/design.md SVC-2, SVC-3,
 * PAY-33, PAY-70): the days of its first part of a term, up to the day before the next billing day, its
 * price before tax, its tax and its total, whether a charge would be ordered, and how many units are free.
 * Nothing is written.
 */
final readonly class ServiceHoldingPreview
{
    /**
     * @param  string  $startsOn  The first day it would pay for: today.
     * @param  string  $endsOn  The last day it would pay for: the day before the next billing day.
     * @param  Money  $priceBeforeTax  Its price after any rule and before tax.
     * @param  Money  $tax  The tax on it.
     * @param  Money  $total  What would be charged.
     * @param  bool  $charges  Whether a charge would be ordered; false where it is priced at nothing.
     * @param  ?int  $freeUnits  How many units are free to the person now: those neither retired nor held, less those the waitlist asks, or for a person offered a unit, less the other offers alone; null for a service with no numbered units.
     */
    public function __construct(
        #[Format(StringFormat::Date)] public string $startsOn,
        #[Format(StringFormat::Date)] public string $endsOn,
        public Money $priceBeforeTax,
        public Money $tax,
        public Money $total,
        public bool $charges,
        public ?int $freeUnits,
    ) {}

    /**
     * The answer for a price of a take.
     *
     * @param  ServiceTakePrice  $price  The price.
     */
    public static function of(ServiceTakePrice $price): self
    {
        return new self(
            $price->days->startsOn,
            $price->days->endsOn,
            Money::of($price->line->beforeTax()),
            Money::of($price->line->tax()),
            Money::of($price->line->total()),
            $price->charges(),
            $price->freeUnits,
        );
    }
}
