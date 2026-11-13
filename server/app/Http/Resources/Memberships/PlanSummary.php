<?php

declare(strict_types=1);

namespace App\Http\Resources\Memberships;

use App\Models\Memberships\Plan as PlanRecord;
use App\Support\PublicId;

/**
 * Enough of a plan to name it.
 */
final readonly class PlanSummary
{
    /**
     * @param  PublicId  $id  The plan's id.
     * @param  string  $name  Its name.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
    ) {}

    /**
     * The summary of a plan.
     *
     * @param  PlanRecord  $plan  The plan.
     */
    public static function of(PlanRecord $plan): self
    {
        return new self($plan->publicId(), $plan->name);
    }
}
