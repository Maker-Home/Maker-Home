<?php

declare(strict_types=1);

namespace App\Http\Requests\Reimbursements;

use App\Enums\Reimbursements\ReimbursementMethod;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\LedgerFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Memberships\Money;
use Illuminate\Validation\Rule;

/**
 * The input of approving a reimbursement request (docs/design.md PAY-75, PAY-76): the amount approved where it
 * differs from what was asked, and why, and the way it is paid back where it is not the way asked.
 */
#[Describes('What is approved, any amount not below nothing, in the request\'s currency. Left out for the amount asked.', field: 'amount')]
#[Describes('A count of minor units, at least nothing; otherwise it is refused with malformed.', field: 'amount.amount')]
#[Describes('An ISO 4217 currency code: the request\'s own, or it is refused with malformed.', field: 'amount.currency')]
#[Describes('Why the amount approved differs from what was asked, as the person who asked reads it. Required where it differs, or it is refused with malformed.', field: 'reason')]
#[Describes('How it is paid back: paidOut, a line owed to the person, paid by the payment that pays instructors, or credit on their account. Left out for the way the person asked. Credit is above nothing: approving nothing as credit is refused with malformed.', field: 'method')]
#[Example(['amount' => ['amount' => 2000, 'currency' => 'USD'], 'reason' => 'Half the plywood went to another class.', 'method' => 'credit'])]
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
            'method' => ['sometimes', Rule::enum(ReimbursementMethod::class)],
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

    /**
     * The way it is paid back; null for the way the person asked.
     */
    public function way(): ?ReimbursementMethod
    {
        $method = $this->validated('method');

        return is_string($method) ? ReimbursementMethod::from($method) : null;
    }
}
