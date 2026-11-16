<?php

declare(strict_types=1);

namespace App\Support\Pricing;

use App\Support\Memberships\Money;

/**
 * What names one thing whose price is asked (docs/design.md PAY-17, PAY-18): the id of a thing, such as a
 * plan, or an amount the payer chose, such as a donation's, and the day the price is for. Which of the two
 * a type takes is its entry's in {@see QuotableThings}.
 */
final readonly class QuoteAsk
{
    /**
     * @param  ?string  $thingId  The public id of the thing, as it arrived; null where none was given.
     * @param  ?Money  $amount  The amount the payer chose; null where none was given.
     * @param  string  $onDay  The day the price is for, `Y-m-d` in the organization's time zone.
     */
    public function __construct(
        public ?string $thingId,
        public ?Money $amount,
        public string $onDay,
    ) {}
}
