<?php

declare(strict_types=1);

namespace App\Http\Requests\InvoiceAdjustments;

use App\Enums\Ledger\LedgerAdjustmentType;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\LedgerFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\PartOf;
use App\Support\Memberships\Money;
use Illuminate\Validation\Rule;

/**
 * The input of voiding or waiving part or all of a line of an invoice (docs/design.md PAY-5, P7): the type,
 * the line, the amount and the reason.
 */
#[Describes('The line of this invoice it corrects.', field: 'lineId')]
#[Describes('How much of what the line charges, tax included, it takes off, or it is refused with nothingOwed: an amount waived is at most what is still owed on the line; a void is at most what is not yet voided of it, and what was paid of the line beyond what it then stands at comes back to the payer as credit.', field: 'amount')]
#[Describes('A count of minor units above nothing.', field: 'amount.amount')]
#[Describes('An ISO 4217 currency code: the invoice\'s own, or it is refused with currencyRefused.', field: 'amount.currency')]
#[Example(['type' => 'waive', 'lineId' => 'Lm3Qx8RtZ2VwN7cKp4YhBd', 'amount' => ['amount' => 1500, 'currency' => 'USD'], 'reason' => 'The blade was already cracked.'])]
#[PartOf('lineId', 'invoiceId')]
final class CreateInvoiceAdjustmentRequest extends ApiRequest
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
            'type' => ['required', Rule::enum(LedgerAdjustmentType::class)],
            'lineId' => ['required', 'string', LedgerFields::ID_PATTERN],
            ...LedgerFields::moneyRules('amount'),
            'reason' => ['required', 'string', 'min:1', 'max:'.LedgerFields::MOST_WORDS],
        ];
    }

    /**
     * A void, or an amount waived.
     */
    public function type(): LedgerAdjustmentType
    {
        return LedgerAdjustmentType::from((string) $this->validated('type'));
    }

    /**
     * The line, by public id.
     */
    public function lineId(): string
    {
        return (string) $this->validated('lineId');
    }

    /**
     * How much.
     */
    public function amount(): Money
    {
        return LedgerFields::money((array) $this->validated('amount'));
    }

    /**
     * Why.
     */
    public function reason(): string
    {
        return (string) $this->validated('reason');
    }
}
