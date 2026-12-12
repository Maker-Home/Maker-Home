<?php

declare(strict_types=1);

namespace Tests\Support\Stubs;

use App\Contracts\Memberships\TermPlans;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;

/**
 * The plan of a term for a test: a change of plan the test set to wait for a day, and otherwise the plan
 * the default answers.
 */
final class FakeTermPlans implements TermPlans
{
    /** @var array<string, array{from: string, plan: Plan}> A waiting change, by the membership's public id. */
    private array $waiting = [];

    /**
     * @param  TermPlans  $otherwise  What answers a term no waiting change reaches.
     */
    public function __construct(private readonly TermPlans $otherwise) {}

    /**
     * Have a membership's terms from a day on billed at another plan.
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $fromDay  The first day of the first term at the new plan, `Y-m-d`.
     * @param  Plan  $plan  The new plan.
     */
    public function changeFrom(Membership $membership, string $fromDay, Plan $plan): void
    {
        $this->waiting[$membership->public_id] = ['from' => $fromDay, 'plan' => $plan];
    }

    /**
     * The waiting plan for a term from its day on, else what the default answers.
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $termStartsOn  The term's first day.
     */
    #[\Override]
    public function getPlan(Membership $membership, string $termStartsOn): Plan
    {
        $change = $this->waiting[$membership->public_id] ?? null;

        return $change !== null && $termStartsOn >= $change['from'] ? $change['plan'] : $this->otherwise->getPlan($membership, $termStartsOn);
    }

    /**
     * The waiting plan for a term from its day on, else what the default answers, for some memberships.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return \Closure(Membership, string): Plan
     */
    #[\Override]
    public function getPlanResolver(array $memberships): \Closure
    {
        $otherwise = $this->otherwise->getPlanResolver($memberships);
        $waiting = $this->waiting;

        return static function (Membership $membership, string $termStartsOn) use ($otherwise, $waiting): Plan {
            $change = $waiting[$membership->public_id] ?? null;

            return $change !== null && $termStartsOn >= $change['from'] ? $change['plan'] : $otherwise($membership, $termStartsOn);
        };
    }
}
