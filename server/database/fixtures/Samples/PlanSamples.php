<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Contracts\SettingsReader;
use App\Enums\Memberships\PlanTerm;
use App\Models\Memberships\Plan;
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
 * description is given the set's. The public can buy every plan, and its grace period is the set's.
 */
final readonly class PlanSamples implements SampleChapter
{
    /**
     * @param  PlanService  $plans  The plans.
     * @param  SettingsReader  $settings  The organization's currency.
     */
    public function __construct(
        private PlanService $plans,
        private SettingsReader $settings,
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
            $context->plans[$key] = $plan;
        }

        return $made;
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
