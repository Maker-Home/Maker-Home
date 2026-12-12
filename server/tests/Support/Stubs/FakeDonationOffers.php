<?php

declare(strict_types=1);

namespace Tests\Support\Stubs;

use App\Contracts\Donations\DonationOffers;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Support\Ledger\DueItem;
use App\Support\Memberships\Money;
use App\Support\Refusal;

/**
 * Donations added to a purchase for a test: a donation line toward the one price the test gives, for any
 * amount above nothing in the one currency it gives, and a refusal for any other, as the contract says.
 */
final readonly class FakeDonationOffers implements DonationOffers
{
    /** The one price it takes, which has no amount of its own. */
    public const string PRICE_ID = 'samplePriceOfADonationXy';

    /**
     * @param  string  $currency  The currency it takes.
     */
    public function __construct(private string $currency = 'USD') {}

    /**
     * A donation line.
     *
     * @param  string  $itemPriceId  The price it goes toward.
     * @param  ?Money  $amount  The amount given.
     * @param  ?string  $payerPersonId  Who gives it.
     */
    #[\Override]
    public function getDueItem(string $itemPriceId, ?Money $amount, ?string $payerPersonId): DueItem|Refusal
    {
        if ($itemPriceId !== self::PRICE_ID) {
            return new Refusal(RefusalCode::UnknownReference, 'That is not something a donation can go toward here.', 'The fake takes only its own price.', ['itemPriceId' => 'Not a donation given once.']);
        }
        if ($amount === null) {
            return new Refusal(RefusalCode::InvalidArgument, 'Give the amount you choose.', 'The fake\'s price has no amount of its own.', ['amount' => 'Needed for this donation.']);
        }
        if ($amount->amount <= 0) {
            return new Refusal(RefusalCode::InvalidArgument, 'A donation is an amount above nothing.', 'The amount of a donation is above nothing.');
        }
        if ($amount->currency !== $this->currency) {
            return new Refusal(RefusalCode::CurrencyRefused, 'Donations are taken in one currency.', 'The fake takes only its own currency.');
        }

        return new DueItem(InvoiceLineType::Donation, 'sampleDonation', 'A donation', $amount);
    }
}
