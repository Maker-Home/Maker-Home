<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Models\Memberships\Plan;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Memberships\NewPlan;
use App\Support\Memberships\PlanChange;
use App\Support\Refusal;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Plans (docs/design.md MEM-3): the one place a plan is made, changed, found and listed. Who may make
 * or change one is the permission function's (D175); each change is audited. A change of the grace
 * period changes every standing derived from it, past days included, since standing is derived and
 * never stored.
 */
final readonly class PlanService
{
    /**
     * @param  ConnectionInterface  $database  The transaction every change runs in.
     * @param  CursorPager  $pager  Pages the list.
     */
    public function __construct(
        private ConnectionInterface $database,
        private CursorPager $pager,
    ) {}

    /**
     * Make a plan.
     *
     * @param  NewPlan  $plan  Its facts.
     */
    public function create(NewPlan $plan): Plan
    {
        return $this->database->transaction(static function () use ($plan): Plan {
            $record = new Plan([
                'name' => $plan->name,
                'price_amount' => $plan->price->amount,
                'price_currency' => $plan->price->currency,
                'term' => $plan->term,
                'people_covered' => $plan->peopleCovered,
                'grace_period_seconds' => $plan->gracePeriodSeconds,
                'needs_approval' => $plan->needsApproval,
                'public_can_buy' => $plan->publicCanBuy,
            ]);
            $record->save();

            return $record;
        });
    }

    /**
     * Change a plan: each fact given, and nothing else. A change that changes nothing writes nothing.
     *
     * @param  Plan  $plan  The plan.
     * @param  PlanChange  $change  What changes.
     */
    public function change(Plan $plan, PlanChange $change): Plan
    {
        return $this->database->transaction(static function () use ($plan, $change): Plan {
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
            $plan->fill($values);
            if ($plan->isDirty()) {
                $plan->save();
            }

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
     * One page of the plans, the oldest first.
     *
     * @param  PageRequest  $page  The page asked for.
     * @return Page<Plan>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = Plan::query()->orderBy('id');

        /** @var Page<Plan>|Refusal */
        return $this->pager->page($query, $page);
    }
}
