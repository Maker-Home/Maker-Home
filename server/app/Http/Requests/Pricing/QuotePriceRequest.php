<?php

declare(strict_types=1);

namespace App\Http\Requests\Pricing;

use App\Enums\Ledger\InvoiceLineKind;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Memberships\PlanFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\NamedInput;
use App\Support\Memberships\Money;
use Illuminate\Validation\Rule;

/**
 * The input of asking a price (docs/design.md PAY-17, PAY-70): the kind of thing, and its id or the amount
 * the payer chose, and a discount code if the payer has one. Which of the id and the amount a kind takes is
 * the part's that sells it: a membership plan takes its id.
 */
#[NamedInput('amount', 'moneyInput')]
#[Describes('The kind of thing whose price is asked.', field: 'kind')]
#[Describes('The id of the thing, such as a plan the public can buy, for a kind priced by what it is. A kind whose amount is the payer\'s, such as a donation, takes amount instead.', field: 'thingId')]
#[Describes('A count of minor units.', field: 'amount.amount')]
#[Describes('An ISO 4217 currency code.', field: 'amount.currency')]
#[Describes('A discount code the payer typed, in any case. A code that cannot be used is refused, whatever the reason, and counted as a wrong guess against the caller\'s address.', field: 'code')]
#[Example(['kind' => 'membershipTerm', 'thingId' => 'h4Tq9ZsLw2RxK7nVb5McJp', 'code' => 'SPRING-25'])]
final class QuotePriceRequest extends ApiRequest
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
            'kind' => ['required', Rule::enum(InvoiceLineKind::class)],
            'thingId' => ['sometimes', 'string', PlanFields::ID_PATTERN],
            'amount' => ['sometimes', 'array', 'min:1'],
            'amount.amount' => ['required_with:amount', 'integer:strict'],
            'amount.currency' => ['required_with:amount', 'string', PlanFields::CURRENCY_PATTERN],
            'code' => ['sometimes', 'string', 'min:1', 'max:40'],
        ];
    }

    /**
     * The kind of thing.
     */
    public function kind(): InvoiceLineKind
    {
        return InvoiceLineKind::from((string) $this->validated('kind'));
    }

    /**
     * The thing's id; null where none was sent.
     */
    public function thingId(): ?string
    {
        $id = $this->validated('thingId');

        return is_string($id) ? $id : null;
    }

    /**
     * The amount the payer chose; null where none was sent.
     */
    public function amount(): ?Money
    {
        return $this->has('amount') ? new Money((int) $this->validated('amount.amount'), (string) $this->validated('amount.currency')) : null;
    }

    /**
     * The code as typed; null where none was sent.
     */
    public function code(): ?string
    {
        $code = $this->validated('code');

        return is_string($code) ? $code : null;
    }
}
