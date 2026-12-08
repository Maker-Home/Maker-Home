<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Violations;

use App\Http\Resources\Violations\ViolationType;
use App\Models\Violations\ViolationType as ViolationTypeRecord;

/**
 * Read a violation type (docs/design.md VIO-1), retired or not: the type's own page reads it to draw its form.
 */
final readonly class ReadViolationType
{
    /**
     * Read it.
     *
     * @param  ViolationTypeRecord  $violationTypeId  The type the path names.
     */
    public function __invoke(ViolationTypeRecord $violationTypeId): ViolationType
    {
        return ViolationType::of($violationTypeId);
    }
}
