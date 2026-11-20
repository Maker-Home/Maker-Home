<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\People\Households;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Memberships\Standing;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\Memberships\PlanGracePeriod;
use App\Models\People\Household;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\Memberships\Money;
use App\Support\Memberships\NewPlan;
use App\Support\Memberships\PlanChange;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Plans (docs/design.md MEM-2, MEM-3, MEM-17): the one place a plan is made, changed, found and
 * listed. Who may make or change one is the permission function's (D175); each change is audited.
 *
 * A grace period is kept with the day it began to apply: a plan is made with today as that day, and a
 * change of the grace keeps the one it replaces as a {@see PlanGracePeriod} and starts the new one
 * today, so standing for a day before the change still reads the grace that held then. A price is
 * never below nothing. A change of how many people a plan covers is refused below the people of the
 * largest household a membership on it that has not ended covers now, so a family plan is never smaller
 * than a household it covers; the change takes the plan's row for update, and opening a membership
 * reads it under a shared lock, so the two take turns.
 */
final readonly class PlanService
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  CursorPager  $pager  Pages the list.
     * @param  MembershipDays  $days  Today, in the organization's days.
     * @param  Households  $households  Who is in a household a plan covers.
     * @param  StandingService  $standings  Which memberships on a plan have ended.
     * @param  MembershipPlans  $plans  Which memberships are on a plan today, or are to move to it.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private CursorPager $pager,
        private MembershipDays $days,
        private Households $households,
        private StandingService $standings,
        private MembershipPlans $plans,
    ) {}

    /**
     * Make a plan, its grace applying from today.
     *
     * @param  NewPlan  $plan  Its facts.
     * @return Plan|Refusal A refusal with code `malformed` naming `price` for a price below nothing.
     */
    public function create(NewPlan $plan): Plan|Refusal
    {
        $refusal = self::priceRefusal($plan->price);
        if ($refusal !== null) {
            return $refusal;
        }

        return $this->connections->connection()->transaction(function () use ($plan): Plan {
            $record = new Plan([
                'name' => $plan->name,
                'price_amount' => $plan->price->amount,
                'price_currency' => $plan->price->currency,
                'term' => $plan->term,
                'people_covered' => $plan->peopleCovered,
                'grace_period_seconds' => $plan->gracePeriodSeconds,
                'grace_applies_from' => $this->days->today(),
                'needs_approval' => $plan->needsApproval,
                'public_can_buy' => $plan->publicCanBuy,
                'description' => $plan->description,
            ]);
            $record->save();

            return $record;
        });
    }

    /**
     * Change a plan: each fact given, and nothing else. A change that changes nothing writes nothing.
     *
     * @param  Plan  $plan  The plan; it is given the stored values after the change.
     * @param  PlanChange  $change  What changes.
     * @return Plan|Refusal A refusal: `malformed` naming `price` for a price below nothing, or
     *                      `stillDependedOn` naming `peopleCovered` for fewer people than a household a
     *                      membership on it covers.
     */
    public function change(Plan $plan, PlanChange $change): Plan|Refusal
    {
        if ($change->price !== null) {
            $refusal = self::priceRefusal($change->price);
            if ($refusal !== null) {
                return $refusal;
            }
        }

        return $this->connections->connection()->transaction(function () use ($plan, $change): Plan|Refusal {
            $stored = Plan::query()->whereKey($plan->id)->lockForUpdate()->firstOrFail();
            if ($change->peopleCovered !== null && $change->peopleCovered < $stored->people_covered) {
                $largest = $this->largestHouseholdCovered($stored);
                if ($change->peopleCovered < $largest) {
                    return new Refusal(RefusalCode::StillDependedOn, "A membership on this plan covers a household of {$largest}, so the plan covers at least {$largest}.", "peopleCovered {$change->peopleCovered} is below the {$largest} people of a household a membership on the plan covers (MEM-2).", ['peopleCovered' => "At least {$largest}."]);
                }
            }
            $values = array_filter([
                'name' => $change->name,
                'price_amount' => $change->price?->amount,
                'price_currency' => $change->price?->currency,
                'term' => $change->term,
                'people_covered' => $change->peopleCovered,
                'grace_period_seconds' => $change->gracePeriodSeconds,
                'needs_approval' => $change->needsApproval,
                'public_can_buy' => $change->publicCanBuy,
            ], static fn (mixed $value): bool => $value !== null);
            $graceBefore = $stored->grace_period_seconds;
            $graceFrom = $stored->grace_applies_from;
            $stored->fill($values);
            if ($change->changesDescription) {
                $stored->description = $change->description;
            }
            if ($stored->isDirty('grace_period_seconds')) {
                (new PlanGracePeriod(['plan_id' => $stored->id, 'grace_period_seconds' => $graceBefore, 'applies_from' => $graceFrom]))->save();
                $stored->grace_applies_from = $this->days->today();
            }
            if ($stored->isDirty()) {
                $stored->save();
            }
            $plan->setRawAttributes($stored->getAttributes(), true);

            return $plan;
        });
    }

    /**
     * A plan by its public id, or null.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    public function find(string $publicId): ?Plan
    {
        return Plan::query()->where('public_id', $publicId)->first();
    }

    /**
     * One page of the plans, the oldest first: every plan, or only those joined online, which the public
     * can buy and which need no approval (MEM-4).
     *
     * @param  PageRequest  $page  The page asked for.
     * @param  bool  $joinedOnline  Whether only the plans joined online are listed.
     * @return Page<Plan>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(PageRequest $page, bool $joinedOnline = false): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = Plan::query()->orderBy('id');
        if ($joinedOnline) {
            $query->where('public_can_buy', true)->where('needs_approval', false);
        }

        /** @var Page<Plan>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * How many people the largest household covered now by a membership on a plan that has not ended
     * holds, or by one scheduled to move to the plan; 0 where none covers one.
     *
     * @param  Plan  $plan  The plan.
     */
    private function largestHouseholdCovered(Plan $plan): int
    {
        /** @var list<Membership> $memberships */
        $memberships = array_values(Membership::query()->whereNotNull('household_id')
            ->where(fn (Builder $onPlan): Builder => $this->plans->whereOnPlanNow($onPlan, [$plan->id])->orWhereIn('id', $this->plans->movingTo($plan)))
            ->orderBy('id')->get()->all());
        $standings = $this->standings->ownStandingsAt($memberships, $this->days->now());
        $largest = 0;
        foreach ($memberships as $membership) {
            if ($standings[$membership->id] === Standing::Ended) {
                continue;
            }
            $household = Household::query()->whereKey($membership->household_id)->first();
            if ($household !== null) {
                $largest = max($largest, count($this->households->people($household)));
            }
        }

        return $largest;
    }

    /**
     * The refusal of a price below nothing, if it is one.
     *
     * @param  Money  $price  The price.
     */
    private static function priceRefusal(Money $price): ?Refusal
    {
        return $price->amount < 0 ? StandardRefusals::malformed(['price' => 'A price is zero or more.']) : null;
    }
}
