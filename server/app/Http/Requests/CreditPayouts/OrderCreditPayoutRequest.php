<?php

declare(strict_types=1);

namespace App\Http\Requests\CreditPayouts;

use App\Enums\Ledger\LedgerExternalMethod;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\LedgerFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Memberships\Money;
use Illuminate\Validation\Rule;

/**
 * The input of ordering a person's credit paid out to them outside the system (docs/design.md PAY-41):
 * the amount, how it is paid and a note.
 */
#[Describes('How much of the person\'s credit to pay out: at most what they have in credit, or it is refused with notEnoughCredit.', field: 'amount')]
#[Describes('A count of minor units above nothing.', field: 'amount.amount')]
#[Describes('An ISO 4217 currency code: the organization\'s own, or it is refused with currencyRefused.', field: 'amount.currency')]
#[Describes('A note: where the check is to go.', field: 'note')]
#[Example(['amount' => ['amount' => 1500, 'currency' => 'USD'], 'method' => 'check', 'note' => 'Mailed to the address on file.'])]
final class OrderCreditPayoutRequest extends ApiRequest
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
            ...LedgerFields::moneyRules('amount'),
            'method' => ['required', Rule::enum(LedgerExternalMethod::class)],
            'note' => ['sometimes', 'nullable', 'string', 'max:'.LedgerFields::MOST_WORDS],
        ];
    }

    /**
     * How much.
     */
    public function amount(): Money
    {
        return LedgerFields::money((array) $this->validated('amount'));
    }

    /**
     * How it is paid.
     */
    public function howPaid(): LedgerExternalMethod
    {
        return LedgerExternalMethod::from((string) $this->validated('method'));
    }

    /**
     * The note; null for none.
     */
    public function note(): ?string
    {
        $note = $this->validated('note');

        return is_string($note) ? $note : null;
    }
}
