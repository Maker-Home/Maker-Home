<?php

declare(strict_types=1);

namespace App\Http\Resources\Memberships;

use App\Enums\Memberships\PlanTerm;
use App\Models\Memberships\Plan as PlanRecord;
use App\Support\PublicId;

/**
 * A plan, as the API gives it (docs/design.md MEM-3). What a plan grants in another part is added with
 * that part.
 */
final readonly class Plan
{
    /**
     * @param  PublicId  $id  The plan's id.
     * @param  string  $name  Its name.
     * @param  Money  $price  The price for one term.
     * @param  PlanTerm  $term  The term.
     * @param  int  $peopleCovered  How many people the plan covers.
     * @param  int  $gracePeriodSeconds  How long past the paid-through date a membership on this plan is in grace.
     * @param  bool  $needsApproval  Whether an admin approves a membership on this plan before it starts (MEM-5).
     * @param  bool  $allowsPause  Whether a membership on this plan may be paused (MEM-8).
     * @param  bool  $publicCanBuy  Whether the public can buy it. Where false, only admins assign it.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  \DateTimeInterface  $updatedAt  When it last changed.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public Money $price,
        public PlanTerm $term,
        public int $peopleCovered,
        public int $gracePeriodSeconds,
        public bool $needsApproval,
        public bool $allowsPause,
        public bool $publicCanBuy,
        public \DateTimeInterface $createdAt,
        public \DateTimeInterface $updatedAt,
    ) {}

    /**
     * The answer for a plan.
     *
     * @param  PlanRecord  $plan  The plan, saved.
     */
    public static function of(PlanRecord $plan): self
    {
        return new self(
            $plan->publicId(),
            $plan->name,
            Money::of($plan->price()),
            $plan->term,
            $plan->people_covered,
            $plan->grace_period_seconds,
            $plan->needs_approval,
            $plan->allows_pause,
            $plan->public_can_buy,
            $plan->created_at,
            $plan->updated_at,
        );
    }
}
