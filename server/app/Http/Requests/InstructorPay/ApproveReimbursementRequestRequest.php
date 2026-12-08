<?php

declare(strict_types=1);

namespace App\Http\Requests\InstructorPay;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\LedgerFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Memberships\Money;

/**
 * The input of approving a reimbursement request (docs/design.md INS-10): the amount approved where it differs
 * from what was asked, and why.
 */
#[Describes('What is approved, any amount not below nothing, in the request\'s currency. Left out for the amount asked.', field: 'amount')]
#[Describes('A count of minor units, at least nothing; otherwise it is refused with malformed.', field: 'amount.amount')]
#[Describes('An ISO 4217 currency code: the request\'s own, or it is refused with malformed.', field: 'amount.currency')]
#[Describes('Why the amount approved differs from what was asked, as the instructor reads it. Required where it differs, or it is refused with malformed.', field: 'reason')]
#[Example(['amount' => ['amount' => 2000, 'currency' => 'USD'], 'reason' => 'Half the plywood went to another class.'])]
final class ApproveReimbursementRequestRequest extends ApiRequest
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
            'amount' => ['sometimes', 'array', 'min:1'],
            'amount.amount' => ['required_with:amount', 'integer:strict', 'min:0', 'max:'.Money::LARGEST],
            'amount.currency' => ['required_with:amount', 'string', LedgerFields::CURRENCY_PATTERN],
            'reason' => ['sometimes', 'string', 'min:1', 'max:'.LedgerFields::MOST_WORDS],
        ];
    }

    /**
     * What is approved; null for the amount asked.
     */
    public function amount(): ?Money
    {
        $amount = $this->validated('amount');

        return is_array($amount) ? LedgerFields::money($amount) : null;
    }

    /**
     * Why the amount approved differs; null where none was sent.
     */
    public function reason(): ?string
    {
        $reason = $this->validated('reason');

        return is_string($reason) ? $reason : null;
    }
}
