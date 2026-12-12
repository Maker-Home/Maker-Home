<?php

declare(strict_types=1);

namespace App\Http\Requests\Purchases;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\LedgerFields;
use App\Http\Requests\Memberships\PlanFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\PartOf;
use App\Support\Memberships\Money;

/**
 * The input of adding a donation to a purchase (docs/design.md PAY-18, POR-20): the purchase's secret, the
 * donation item's price paid once that it goes toward, and the amount given where that price has none.
 * Whether the price fits, and whether an amount belongs with it, are the operation's to answer, with
 * `unknownReference` and `invalidArgument`.
 */
#[Describes('The secret the purchase was made with, which is its credential: its id alone is none.', field: 'secret')]
#[Describes('The price paid once of the donation item the gift goes toward, as the item lists it: an item that anyone may give, offered at that price.', field: 'itemPriceId')]
#[Describes('The amount given once, above nothing, in the currency the organization charges in: given where the price has no amount of its own, and only there, or the call is refused with invalidArgument.', field: 'amount')]
#[Describes('A count of minor units above nothing.', field: 'amount.amount')]
#[Describes('An ISO 4217 currency code.', field: 'amount.currency')]
#[Example(['secret' => 'sample-secret', 'itemPriceId' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'amount' => ['amount' => 1000, 'currency' => 'USD']])]
#[PartOf('itemPriceId', 'purchaseId')]
final class SetPurchaseDonationRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'secret' => ['required', 'string', 'max:'.PurchaseSecretRequest::SECRET_MAX_LENGTH],
            'itemPriceId' => ['required', 'string', PlanFields::ID_PATTERN],
            'amount' => ['sometimes', 'array', 'min:1'],
            'amount.amount' => ['required_with:amount', 'integer:strict', 'min:1', 'max:'.Money::LARGEST],
            'amount.currency' => ['required_with:amount', 'string', LedgerFields::CURRENCY_PATTERN],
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
     * The public id of the price the gift goes toward.
     */
    public function itemPriceId(): string
    {
        return (string) $this->validated('itemPriceId');
    }

    /**
     * The amount given; null where none was sent.
     */
    public function amount(): ?Money
    {
        $amount = $this->validated('amount');

        return is_array($amount) ? LedgerFields::money($amount) : null;
    }
}
