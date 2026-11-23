<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Contracts\SettingsReader;
use App\Enums\Memberships\PlanTerm;
use App\Models\Memberships\Plan;
use App\Services\Memberships\PlanAccessLimits;
use App\Services\Memberships\PlanService;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Memberships\Money;
use App\Support\Memberships\NewPlan;
use App\Support\Memberships\PlanChange;
use App\Support\Refusal;
use App\Support\System\SystemSettings;

/**
 * The fifth chapter of the sample set: the plans, with the prices the organization states and a short
 * description of each, each found by its name and made where it is not there. A plan found with no
 * description is given the set's. The public can buy every plan, and its grace period is the set's. A plan
 * the set limits is given its areas and its hours where it has none, and left alone where it has some.
 */
final readonly class PlanSamples implements SampleChapter
{
    /**
     * @param  PlanService  $plans  The plans.
     * @param  SettingsReader  $settings  The organization's currency.
     * @param  PlanAccessLimits  $limits  Reads the areas a plan grants and its hours.
     * @param  SampleAreas  $areas  Finds the sample areas a plan grants by name, wherever they now stand.
     */
    public function __construct(
        private PlanService $plans,
        private SettingsReader $settings,
        private PlanAccessLimits $limits,
        private SampleAreas $areas,
    ) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'plans';
    }

    /**
     * What the chapter holds.
     */
    #[\Override]
    public function words(): string
    {
        return 'plans';
    }

    /**
     * Find or make every plan.
     *
     * @param  SampleContext  $context  The load.
     *
     * @throws \LogicException When a plan is refused.
     */
    #[\Override]
    public function start(SampleContext $context): int
    {
        $byName = [];
        foreach (AreaSamples::every(fn (PageRequest $page): Page|Refusal => $this->plans->page($page)) as $plan) {
            $byName[$plan->name] ??= $plan;
        }
        $made = 0;
        foreach (SampleSetWords::PLANS as $key => [$name, $price, $term, $covered, $description]) {
            $plan = $byName[$name] ?? null;
            if ($plan === null) {
                $plan = $this->plans->create(new NewPlan(
                    $name,
                    new Money($price, $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY)),
                    PlanTerm::from($term),
                    $covered,
                    SampleSetWords::GRACE_DAYS * Plan::SECONDS_A_DAY,
                    false,
                    true,
                    $description,
                ));
                $made++;
            } elseif ($plan->description === null) {
                $plan = $this->plans->change($plan, new PlanChange(changesDescription: true, description: $description));
            }
            if ($plan instanceof Refusal) {
                throw new \LogicException("The sample plan {$name} was refused: {$plan->devMessage}");
            }
            $this->limit($key, $plan);
            $context->plans[$key] = $plan;
        }

        return $made;
    }

    /**
     * Give a plan the areas and the hours the set gives it, each where the plan has none.
     *
     * @param  string  $key  The plan's key.
     * @param  Plan  $plan  The plan.
     *
     * @throws \LogicException When an area of the set is not there, or a setting is refused.
     */
    private function limit(string $key, Plan $plan): void
    {
        $names = SampleSetWords::PLAN_AREAS[$key] ?? [];
        if ($names !== [] && ($this->limits->areasOf([$plan])[$plan->id] ?? []) === []) {
            $ids = array_map(fn (string $name): string => $this->areas->named($name)->public_id ?? throw new \LogicException("The sample area {$name} is not there."), $names);
            $set = $this->plans->change($plan, new PlanChange(areaIds: $ids));
            if ($set instanceof Refusal) {
                throw new \LogicException("The areas of the sample plan {$plan->name} were refused: {$set->devMessage}");
            }
        }
        $periods = SampleSetWords::PLAN_HOURS[$key] ?? [];
        if ($periods !== [] && ! isset($this->limits->hoursOf([$plan])[$plan->id])) {
            $set = $this->plans->change($plan, new PlanChange(hours: SampleHours::of($periods)));
            if ($set instanceof Refusal) {
                throw new \LogicException("The hours of the sample plan {$plan->name} were refused: {$set->devMessage}");
            }
        }
    }

    /**
     * The chapter does nothing through the walk.
     *
     * @param  SampleContext  $context  The load.
     * @return list<SampleAction>
     */
    #[\Override]
    public function actions(SampleContext $context): array
    {
        return [];
    }

    /**
     * The chapter adds nothing later.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        return 0;
    }
}
