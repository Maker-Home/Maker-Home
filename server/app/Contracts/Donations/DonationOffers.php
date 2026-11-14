<?php

declare(strict_types=1);

namespace App\Contracts\Donations;

use App\Support\Ledger\DueItem;
use App\Support\Memberships\Money;
use App\Support\Refusal;

/**
 * A donation added to another purchase (docs/design.md PAY-18): the checkout of a joining, a service or a
 * class seat asks for one more thing to bill, which the price quote prices with the rest. It writes
 * nothing: the donation is recorded when the line is paid.
 *
 * Until the donations part binds its own, the default refuses with `unavailable`.
 */
interface DonationOffers
{
    /**
     * The thing to bill for a donation of an amount.
     *
     * @param  Money  $amount  The amount given, above nothing.
     * @param  ?string  $payerPersonId  The public id of the person giving; null for one not yet on record.
     * @return DueItem|Refusal Refused with `unavailable` where donations are not taken, with `malformed`
     *                         for an amount that is not above nothing, and with `currencyRefused` for an
     *                         amount in another currency.
     */
    public function offer(Money $amount, ?string $payerPersonId): DueItem|Refusal;
}
