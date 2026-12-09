<?php

declare(strict_types=1);

namespace App\Http\Requests\Reimbursements;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\LedgerFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of voiding an approved reimbursement request (docs/design.md PAY-77): why, which the person who asked is told.
 */
#[Describes('Why the approval is voided, as the person who asked reads it.', field: 'reason')]
#[Example(['reason' => 'Approved twice by mistake: the same receipt was sent again.'])]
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
