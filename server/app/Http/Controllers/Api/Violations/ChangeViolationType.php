<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Violations;

use App\Http\Requests\Violations\ChangeViolationTypeRequest;
use App\Http\Resources\Violations\ViolationType;
use App\Models\Violations\ViolationType as ViolationTypeRecord;
use App\Services\Violations\ViolationTypes;
use App\Support\Refusal;

/**
 * Change a violation type (docs/design.md VIO-1), retired or not, from its page's Save: any of its fields. Nothing
 * recorded changes: each violation keeps the points, the days and whether the person is told as its type had
 * them when it was recorded.
 */
final readonly class ChangeViolationType
{
    /**
     * @param  ViolationTypes  $types  The types.
     */
    public function __construct(private ViolationTypes $types) {}

    /**
     * Change it.
     *
     * @param  ChangeViolationTypeRequest  $request  The fields sent.
     * @param  ViolationTypeRecord  $violationTypeId  The type the path names.
     * @return ViolationType|Refusal A refusal with code `nameTaken` for a name another type not retired has, in any case.
     */
    public function __invoke(ChangeViolationTypeRequest $request, ViolationTypeRecord $violationTypeId): ViolationType|Refusal
    {
        $type = $this->types->change($violationTypeId, $request->fields());

        return $type instanceof Refusal ? $type : ViolationType::of($type);
    }
}
