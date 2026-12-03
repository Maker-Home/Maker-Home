<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Memberships\PlanFields;
use App\Models\People\ProofType;
use App\Support\Api\InputRecords;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of recording a proof for a lower price (docs/design.md MEM-23): its type and the day it runs
 * out. Who recorded it is the caller, and when is now. Nothing of the document is sent.
 */
#[Describes('The type of proof shown. A retired type is refused as unknownReference.', field: 'proofTypeId')]
#[Describes('The last day the proof holds, as the document shows it, in the organization\'s time zone: today or later.', field: 'runsOutOn')]
#[Example(['proofTypeId' => 'Ab3dEf6hIj9kLm2nOp5qRs', 'runsOutOn' => '2099-06-14'])]
final class RecordProofRequest extends ApiRequest
{
    /**
     * Both fields, required.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'proofTypeId' => ['required', 'string', PlanFields::ID_PATTERN],
            'runsOutOn' => ['required', 'string', PlanFields::DAY_FORMAT],
        ];
    }

    /**
     * The type named, as the step that resolves input ids found it; null for none.
     */
    public function proofType(): ?ProofType
    {
        return InputRecords::of($this)->one('proofTypeId', ProofType::class);
    }

    /**
     * The day it runs out, `Y-m-d`.
     */
    public function runsOutOn(): string
    {
        return (string) $this->validated('runsOutOn');
    }
}
