<?php

declare(strict_types=1);

namespace App\Http\Requests\Payments;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\LedgerFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of releasing a payment's credit awaiting a decision for its payer to spend (docs/design.md
 * PAY-41): why.
 */
#[Describes('Why the credit is kept for the payer to spend, as the treasurer writes it.', field: 'reason')]
#[Example(['reason' => 'The class was full; the payer asked to keep it for the next one.'])]
final class ReleasePaymentCreditRequest extends ApiRequest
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
            'reason' => ['required', 'string', 'min:1', 'max:'.LedgerFields::MOST_WORDS],
        ];
    }

    /**
     * Why.
     */
    public function reason(): string
    {
        return (string) $this->validated('reason');
    }
}
