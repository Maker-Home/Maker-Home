<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Violations;

use App\Http\Resources\Violations\Violation;
use App\Models\Violations\Violation as ViolationRecord;
use App\Services\Violations\ViolationResources;

/**
 * Read a violation whole (docs/design.md VIO-7, VIO-10): a violation's own page reads it, with its type as a
 * reference, its points, until when it counts, where it stands, who recorded it, its review, its withdrawal, its
 * files and its links. Read by the permission that reads violations, which a steward holds for the violations
 * under their area; anyone else is refused as for a violation that does not exist.
 */
final readonly class ReadViolation
{
    /**
     * @param  ViolationResources  $resources  The answer.
     */
    public function __construct(private ViolationResources $resources) {}

    /**
     * Read it.
     *
     * @param  ViolationRecord  $violationId  The violation the path names.
     */
    public function __invoke(ViolationRecord $violationId): Violation
    {
        return $this->resources->one($violationId);
    }
}
