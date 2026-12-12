<?php

declare(strict_types=1);

namespace App\Support\LegacySubscriptions;

use App\Support\Memberships\Money;

/**
 * What a legacy subscription's history says of it now, worked out when asked and never stored
 * (docs/design.md PAY-53, INT-16, P6): the amount and interval of the newest report that gives each, by
 * the payment company's own time, or those it was made with where no report gives one, and the day of its
 * newest payment received.
 */
final readonly class LegacySubscriptionDetails
{
    /**
     * @param  ?Money  $amount  The amount last seen; null where nothing gives one.
     * @param  ?int  $intervalMonths  The interval last seen, in months; null where nothing gives one.
     * @param  ?string  $lastPaymentOn  The day of the newest payment received, `Y-m-d` in the organization's time zone; null for none.
     */
    public function __construct(
        public ?Money $amount,
        public ?int $intervalMonths,
        public ?string $lastPaymentOn,
    ) {}
}
