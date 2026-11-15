<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

use App\Http\Resources\Memberships\Money;

/**
 * An event's prices as it states them (docs/design.md EVT-5; decision 15 of the plan), each before tax and
 * before any discount, given to every caller: a member's, a nonmember's and a materials fee. Zero is free,
 * and none is not stated: an event for members states no nonmember's price, and one a person signs up for
 * elsewhere states none at all.
 */
final readonly class CalendarPrices
{
    /**
     * @param  ?Money  $member  A member's price; null for none stated.
     * @param  ?Money  $nonmember  A nonmember's price; null for none stated.
     * @param  ?Money  $materialsFee  The materials fee; null for none.
     */
    public function __construct(
        public ?Money $member,
        public ?Money $nonmember,
        public ?Money $materialsFee,
    ) {}
}
