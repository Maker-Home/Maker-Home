<?php

declare(strict_types=1);

namespace App\Support\Registrations;

use App\Support\Ledger\DueItem;
use App\Support\Memberships\Money;

/**
 * What a change of a registration to another pricing level costs or gives back (docs/design.md EVT-44): the
 * new level priced as it would be for its person today, line by line against what the registration's seat
 * and materials fee were paid at.
 */
final readonly class PricingLevelChangeQuote
{
    /**
     * @param  list<DueItem>  $toPay  The things to bill for what costs more, the seat's before the materials
     *                                fee's, each at its price before tax; none where nothing costs more.
     * @param  Money  $cost  What is paid, tax included: nothing where nothing costs more.
     * @param  array<int, int>  $back  What goes back of each line of the registration, in minor units, by the
     *                                 line's row key; empty where nothing costs less.
     * @param  Money  $givenBack  What goes back in all, tax included: nothing where nothing costs less.
     * @param  ?Money  $seatPrice  The new level's seat price for the person, before any discount and tax; null for a registration given at no charge.
     */
    public function __construct(
        public array $toPay,
        public Money $cost,
        public array $back,
        public Money $givenBack,
        public ?Money $seatPrice,
    ) {}
}
