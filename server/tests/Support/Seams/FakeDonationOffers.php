<?php

declare(strict_types=1);

namespace Tests\Support\Seams;

use App\Contracts\Donations\DonationOffers;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Support\Ledger\DueItem;
use App\Support\Memberships\Money;
use App\Support\Refusal;

/**
 * Donations added to a purchase for a test: a donation line for any amount above nothing in the one
 * currency the test gives, and a refusal for any other, as the contract says.
 */
final readonly class FakeDonationOffers implements DonationOffers
{
    /**
     * @param  string  $currency  The currency it takes.
     */
    public function __construct(private string $currency = 'USD') {}

    /**
     * A donation line.
     *
     * @param  Money  $amount  The amount given.
     * @param  ?string  $payerPersonId  Who gives it.
     */
    #[\Override]
    public function offer(Money $amount, ?string $payerPersonId): DueItem|Refusal
    {
        if ($amount->amount <= 0) {
            return new Refusal(RefusalCode::Malformed, 'A donation is an amount above nothing.', 'The amount of a donation is above nothing.');
        }
        if ($amount->currency !== $this->currency) {
            return new Refusal(RefusalCode::CurrencyRefused, 'Donations are taken in one currency.', 'The fake takes only its own currency.');
        }

        return new DueItem(InvoiceLineType::Donation, 'sampleDonation', 'A donation', $amount);
    }
}
