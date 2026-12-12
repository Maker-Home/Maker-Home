<?php

declare(strict_types=1);

namespace App\Contracts\Donations;

use App\Support\Ledger\DueItem;
use App\Support\Memberships\Money;
use App\Support\Refusal;

/**
 * A donation added to another purchase (docs/design.md PAY-18, POR-20): the checkout of a joining or a class
 * seat asks for one more thing to bill, toward a donation item the giver chose by its price paid once, which
 * the price quote prices with the rest. It writes nothing: the gift is recorded when the line is paid.
 *
 * Until the items part binds its own, the default refuses with `unavailable`.
 */
interface DonationOffers
{
    /**
     * The thing to bill for a donation given once toward an item, at a price of it.
     *
     * @param  string  $itemPriceId  The public id of the price, as it arrived.
     * @param  ?Money  $amount  The amount given, where the price has none; null where it has its own.
     * @param  ?string  $payerPersonId  The public id of the person giving; null for one not yet on record.
     * @return DueItem|Refusal Refused with `unavailable` where donations are not taken; with
     *                         `unknownReference` naming `itemPriceId` for a price that is not a donation's
     *                         paid once, offered, of an item offered that anyone may give; with `invalidArgument`
     *                         naming `amount` for an amount left out where the price has none, given where
     *                         it has one, or not above nothing; and with `currencyRefused` for an amount in
     *                         another currency.
     */
    public function getDueItem(string $itemPriceId, ?Money $amount, ?string $payerPersonId): DueItem|Refusal;
}
