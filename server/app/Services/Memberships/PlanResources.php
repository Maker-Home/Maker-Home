<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Http\Resources\Memberships\Plan as PlanResource;
use App\Models\Memberships\Plan;

/**
 * The answers for plans (docs/design.md MEM-3, ACC-16): the one place a plan's answer is put together, the
 * areas it grants and its hours with it, each read once for all the plans of an answer, so a page of plans
 * costs the same few statements as one.
 */
final readonly class PlanResources
{
    /**
     * @param  PlanAccessLimits  $limits  The areas each plan grants and its hours.
     * @param  FirstTerms  $firstTerms  The program each plan's first term starts after.
     */
    public function __construct(
        private PlanAccessLimits $limits,
        private FirstTerms $firstTerms,
    ) {}

    /**
     * The answer for one plan.
     *
     * @param  Plan  $plan  The plan, saved.
     */
    public function one(Plan $plan): PlanResource
    {
        return $this->page([$plan])[0];
    }

    /**
     * The answers for some plans, in their order, in three statements however many.
     *
     * @param  list<Plan>  $plans  The plans, saved.
     * @return list<PlanResource>
     */
    public function page(array $plans): array
    {
        $areas = $this->limits->areasOf($plans);
        $hours = $this->limits->hoursOf($plans);
        $programs = $this->firstTerms->programsOf($plans);

        return array_map(static fn (Plan $plan): PlanResource => PlanResource::of($plan, $areas[$plan->id] ?? [], $hours[$plan->id] ?? null, $programs[$plan->id] ?? null), $plans);
    }
}
