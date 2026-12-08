<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Violations;

use App\Http\Resources\Violations\ViolationType;
use App\Models\Violations\ViolationType as ViolationTypeRecord;
use App\Services\Violations\ViolationTypes;
use App\Support\Refusal;

/**
 * Retire a violation type (docs/design.md VIO-1), the Delete of its row on the Violation types page: from now on
 * it is offered on no form. It is kept, and the violations of it keep it and go on counting as they did.
 */
final readonly class RetireViolationType
{
    /**
     * @param  ViolationTypes  $types  The types.
     */
    public function __construct(private ViolationTypes $types) {}

    /**
     * Retire it.
     *
     * @param  ViolationTypeRecord  $violationTypeId  The type the path names.
     * @return ViolationType|Refusal A refusal with code `alreadyRetired` for a type retired already.
     */
    public function __invoke(ViolationTypeRecord $violationTypeId): ViolationType|Refusal
    {
        $type = $this->types->retire($violationTypeId);

        return $type instanceof Refusal ? $type : ViolationType::of($type);
    }
}
