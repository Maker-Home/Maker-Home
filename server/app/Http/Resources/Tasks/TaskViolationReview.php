<?php

declare(strict_types=1);

namespace App\Http\Resources\Tasks;

use App\Enums\Violations\ViolationThreshold;
use App\Http\Resources\Reference;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\Tasks\ViolationReviewDetails;

/**
 * What a task of Violations to review is about (VIO-5): the person's points now, the threshold
 * reached, and the type and the moment of their newest counting violation, which is the task's record.
 */
#[Example(['points' => 6, 'threshold' => 'suspend', 'occurredAt' => '2030-05-04T18:30:00Z'])]
final readonly class TaskViolationReview
{
    /**
     * @param  int  $points  The person's points now.
     * @param  ViolationThreshold  $threshold  The threshold they reach.
     * @param  Reference  $violationType  The newest counting violation's type.
     * @param  \DateTimeInterface  $occurredAt  When that violation happened.
     */
    public function __construct(
        public int $points,
        public ViolationThreshold $threshold,
        #[References('violationType')] public Reference $violationType,
        public \DateTimeInterface $occurredAt,
    ) {}

    /**
     * The answer for what the task list found.
     *
     * @param  ViolationReviewDetails  $facts  The facts.
     */
    public static function of(ViolationReviewDetails $facts): self
    {
        return new self($facts->points, $facts->threshold, Reference::byId($facts->typeId, $facts->typeName), $facts->occurredAt);
    }
}
