<?php

declare(strict_types=1);

namespace App\Support\Pricing;

use App\Models\People\Person;
use App\Support\Memberships\Money;

/**
 * What names one thing whose price is asked (docs/design.md PAY-17, PAY-18): the id of a thing, such as a
 * plan, or an amount the payer chose, such as a donation's, the day the price is for, and the person it
 * is for where its price depends on who they are. Which of the two
 * a type takes is its entry's in {@see QuotableThings}.
 */
final readonly class QuoteAsk
{
    /**
     * @param  ?string  $thingId  The public id of the thing, as it arrived; null where none was given.
     * @param  ?Money  $amount  The amount the payer chose; null where none was given.
     * @param  string  $onDay  The day the price is for, `Y-m-d` in the organization's time zone.
     * @param  ?Person  $for  Whom the thing is for, where its price depends on the person, as a seat's
     *                        does; null for nobody named.
     * @param  ?string  $pricingLevelId  The pricing level of a seat or its materials, where the thing is a session's (EVT-43); null for none named.
     */
    public function __construct(
        public ?string $thingId,
        public ?Money $amount,
        public string $onDay,
        public ?Person $for = null,
        public ?string $pricingLevelId = null,
    ) {}
}
