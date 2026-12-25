<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Violations;

use App\Http\Resources\Violations\ViolationType;
use App\Models\Violations\ViolationType as ViolationTypeRecord;

/**
 * Read a violation type (VIO-1), retired or not.
 *
 * A retired type is offered on no form. A violation keeps the points, the days and whether the person
 * is told as its type had them when it was recorded, so a change to a type changes nothing recorded.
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
