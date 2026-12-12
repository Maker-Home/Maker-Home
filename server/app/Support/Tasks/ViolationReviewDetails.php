<?php

declare(strict_types=1);

namespace App\Support\Tasks;

use App\Enums\Violations\ViolationThreshold;
use App\Support\PublicId;

/**
 * What a task of Violations to review is about (docs/design.md VIO-5): the person's points and the threshold
 * they reach, and the type and the day of their newest counting violation.
 */
final readonly class ViolationReviewDetails
{
    /**
     * @param  int  $points  The person's points now.
     * @param  ViolationThreshold  $threshold  The threshold they reach.
     * @param  PublicId  $typeId  The newest counting violation's type.
     * @param  string  $typeName  That type's name.
     * @param  \DateTimeImmutable  $occurredAt  When that violation happened.
     */
    public function __construct(
        public int $points,
        public ViolationThreshold $threshold,
        public PublicId $typeId,
        public string $typeName,
        public \DateTimeImmutable $occurredAt,
    ) {}
}
