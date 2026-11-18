<?php

declare(strict_types=1);

namespace App\Http\Requests\InstructorPay;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\LedgerFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Memberships\Money;

/**
 * The input of setting what an instructor earned for a class (docs/design.md INS-5): the figure the
 * instructor is to have for the class, never below nothing, and the reason.
 */
#[Describes('The figure the instructor is to have for the class, in all: not a difference. Nothing is allowed.', field: 'amount')]
#[Describes('A count of minor units, at least nothing. Below nothing is refused with malformed.', field: 'amount.amount')]
#[Describes('An ISO 4217 currency code: the line\'s own, or it is refused with malformed.', field: 'amount.currency')]
#[Describes('Why, in the treasurer\'s words.', field: 'reason')]
#[Example(['amount' => ['amount' => 3500, 'currency' => 'USD'], 'reason' => 'The second meeting was cut short.'])]
final class CorrectInstructorEarningRequest extends ApiRequest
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
            'amount' => ['required', 'array'],
            'amount.amount' => ['required', 'integer:strict', 'min:0', 'max:'.LedgerFields::MOST_MINOR_UNITS],
            'amount.currency' => ['required', 'string', LedgerFields::CURRENCY_PATTERN],
            'reason' => ['required', 'string', 'min:1', 'max:'.LedgerFields::MOST_WORDS],
        ];
    }

    /**
     * The figure, at least nothing.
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
