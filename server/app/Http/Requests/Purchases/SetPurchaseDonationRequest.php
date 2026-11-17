<?php

declare(strict_types=1);

namespace App\Http\Requests\Purchases;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\LedgerFields;
use App\Support\Contract\Describes;
use App\Support\Memberships\Money;

/**
 * The input of adding a donation to a purchase (docs/design.md PAY-18): the purchase's secret and the
 * amount given.
 */
#[Describes('The secret the purchase was made with, which is its credential: its id alone is none.', field: 'secret')]
#[Describes('The amount given once, above nothing, in the currency the organization charges in.', field: 'amount')]
#[Describes('A count of minor units above nothing.', field: 'amount.amount')]
#[Describes('An ISO 4217 currency code.', field: 'amount.currency')]
final class SetPurchaseDonationRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'secret' => ['required', 'string', 'max:'.PurchaseSecretRequest::SECRET_MAX_LENGTH],
            ...LedgerFields::moneyRules('amount'),
        ];
    }

    /**
     * The purchase's secret.
     */
    public function secret(): string
    {
        return (string) $this->validated('secret');
    }

    /**
     * The amount given.
     */
    public function amount(): Money
    {
        return LedgerFields::money((array) $this->validated('amount'));
    }
}
