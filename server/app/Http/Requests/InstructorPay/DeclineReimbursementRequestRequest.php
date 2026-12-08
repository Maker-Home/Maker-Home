<?php

declare(strict_types=1);

namespace App\Http\Requests\InstructorPay;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\LedgerFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of declining a reimbursement request (docs/design.md INS-10): why, which the instructor is told.
 */
#[Describes('Why it is declined, as the instructor who asked reads it.', field: 'reason')]
#[Example(['reason' => 'The receipt is for a personal purchase. Ask again with the receipt for the class\'s supplies.'])]
final class DeclineReimbursementRequestRequest extends ApiRequest
{
    /**
     * The field.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'min:1', 'max:'.LedgerFields::MOST_WORDS]];
    }

    /**
     * Why.
     */
    public function reason(): string
    {
        return (string) $this->validated('reason');
    }
}
