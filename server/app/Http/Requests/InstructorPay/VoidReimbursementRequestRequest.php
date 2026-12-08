<?php

declare(strict_types=1);

namespace App\Http\Requests\InstructorPay;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\LedgerFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of voiding an approved reimbursement request (docs/design.md INS-11): why, which the instructor is told.
 */
#[Describes('Why the approval is voided, as the instructor who asked reads it.', field: 'reason')]
#[Example(['reason' => 'Approved against the wrong class by mistake.'])]
final class VoidReimbursementRequestRequest extends ApiRequest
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
