<?php

declare(strict_types=1);

namespace App\Support\Seams;

use App\Contracts\Donations\DonationOffers;
use App\Contracts\Seams\SeamDefault;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Memberships\Money;
use App\Support\Refusal;

/**
 * Donations added to a purchase until the donations part binds its own (docs/design.md PAY-18): none is
 * taken, so a checkout offers none.
 */
final readonly class RefusingDonationOffers implements DonationOffers, SeamDefault
{
    /**
     * Take none.
     *
     * @param  Money  $amount  The amount that would be given.
     * @param  ?string  $payerPersonId  Who would give it.
     */
    #[\Override]
    public function offer(Money $amount, ?string $payerPersonId): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, 'Donations cannot be accepted yet.', 'Nothing takes donations in this server yet.');
    }
}
