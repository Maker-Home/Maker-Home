<?php

declare(strict_types=1);

namespace App\Http\Requests\RecurringItems;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\ExpectedTotalField;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\NamedInput;
use App\Support\Memberships\Money;

/**
 * The input of renewing a holding (docs/design.md SVC-4, SVC-11, PAY-16, PAY-33): the total its read gave
 * the caller, which the renewal charges or is refused.
 */
#[Describes(RenewRecurringItemRequest::EXPECTED_TOTAL_WORDS, field: ExpectedTotalField::FIELD)]
#[NamedInput(ExpectedTotalField::FIELD, ExpectedTotalField::SCHEMA)]
#[Describes(ExpectedTotalField::AMOUNT_WORDS, field: ExpectedTotalField::FIELD.'.amount')]
#[Describes(ExpectedTotalField::CURRENCY_WORDS, field: ExpectedTotalField::FIELD.'.currency')]
#[Example(['expectedTotal' => ['amount' => 0, 'currency' => 'USD']])]
final class RenewRecurringItemRequest extends ApiRequest
{
    /** What the contract says of the amount the caller was shown. */
    public const string EXPECTED_TOTAL_WORDS = ExpectedTotalField::WORDS_BEFORE.'readRecurringItem gave it as yours.renewal.amountDue'.ExpectedTotalField::WORDS_AFTER;

    /**
     * The field.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return ExpectedTotalField::rules(true);
    }

    /**
     * The amount the caller was shown, which every renewal sends.
     *
     * @throws \LogicException When it is missing, which the rules never let by.
     */
    public function expectedTotal(): Money
    {
        return ExpectedTotalField::of($this) ?? throw new \LogicException('expectedTotal is required.');
    }
}
