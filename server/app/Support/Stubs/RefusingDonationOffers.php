<?php

declare(strict_types=1);

namespace App\Support\Stubs;

use App\Contracts\Donations\DonationOffers;
use App\Contracts\Stubs\StubBinding;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Memberships\Money;
use App\Support\Refusal;

/**
 * Donations added to a purchase until the items part binds its own (docs/design.md PAY-18): none is
 * taken, so a checkout offers none.
 */
final readonly class RefusingDonationOffers implements DonationOffers, StubBinding
{
    /**
     * Take none.
     *
     * @param  string  $itemPriceId  The price it would be given at.
     * @param  ?Money  $amount  The amount that would be given.
     * @param  ?string  $payerPersonId  Who would give it.
     */
    #[\Override]
    public function getDueItem(string $itemPriceId, ?Money $amount, ?string $payerPersonId): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, 'Donations cannot be accepted yet.', 'Nothing takes donations in this server yet.');
    }
}
