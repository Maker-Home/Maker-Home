<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * One entry a payment company's own connection wrote in its clearing account in the books (docs/design.md
 * QBO-9): a sale or a refund, with its day, its amount and the company's reference where the entry carries it.
 */
final readonly class AccountingFeedEntry
{
    /**
     * @param  string  $externalId  The books' id of the entry.
     * @param  string  $day  Its day, `Y-m-d`.
     * @param  int  $amount  What it added to the clearing account, in minor units: below nothing for a refund.
     * @param  string  $currency  Its currency.
     * @param  ?string  $providerReference  The payment company's id for the payment or refund, where the entry carries one; null otherwise.
     */
    public function __construct(
        public string $externalId,
        public string $day,
        public int $amount,
        public string $currency,
        public ?string $providerReference,
    ) {}
}
