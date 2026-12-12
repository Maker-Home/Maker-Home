<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\Memberships\TermPlans;
use App\Enums\Memberships\PlanChangeState;
use App\Models\Ledger\Invoice;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPlanChange;
use App\Models\Memberships\Plan;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Support\Memberships\PlanChangeView;
use App\Support\PublicId;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * The plan a membership is on, on a day (docs/design.md MEM-7, PAY-41, P6): the plan it was opened on, then
 * each change of plan in effect by that day, the latest winning. A change is in effect from its day once it
 * is applied, and a change scheduled for the next billing day is in effect from that day whether or not the
 * daily job has marked it yet; a change pending its charge, failed or removed never is. Nothing stores the
 * present plan a second time: this is the one place that reads `memberships.plan_id`, and a test fails any
 * other read of it under the server's code.
 *
 * It answers the billing schedule which plan a term is billed at ({@see TermPlans}): the plan on the day the
 * term begins, so a change scheduled for the next billing day prices that renewal at the new plan. It reads
 * and writes nothing.
 */
final readonly class MembershipPlans implements TermPlans
{
    /** The states of a change that is in effect from its day. */
    private const array IN_EFFECT = [PlanChangeState::Applied, PlanChangeState::Scheduled];

    /**
     * The plan of a row of `memberships` on a day bound to the one placeholder, in SQL: the latest change in effect
     * by that day, else the plan it was opened on. The states are those of {@see IN_EFFECT}.
     */
    private const string PLAN_ON_DAY = "coalesce((select changes.to_plan_id from membership_plan_changes changes where changes.membership_id = memberships.id and changes.state in ('applied', 'scheduled') and changes.effective_on <= ?::date order by changes.effective_on desc, changes.id desc limit 1), memberships.plan_id)";

    /**
     * @param  MembershipDays  $days  Today, for the plan now.
     */
    public function __construct(private MembershipDays $days) {}

    /**
     * Today, the day the plans now are read for.
     */
    public function today(): string
    {
        return $this->days->today();
    }

    /**
     * The plan a membership is on today.
     *
     * @param  Membership  $membership  The membership.
     */
    public function now(Membership $membership): Plan
    {
        return $this->on($membership, $this->days->today());
    }

    /**
     * The plan each of some memberships is on today, by the membership's row key.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return array<int, Plan>
     */
    public function plansNow(array $memberships): array
    {
        return $this->plansOn($memberships, $this->days->today());
    }

    /**
     * Keep a query of memberships to those on some plans today.
     *
     * @param  Builder<Membership>  $memberships  The query, of the table `memberships` under its own name.
     * @param  list<int>|Builder<Plan>  $planKeys  The plans' row keys, or a query that selects them.
     * @return Builder<Membership>
     */
    public function whereOnPlanNow(Builder $memberships, array|Builder $planKeys): Builder
    {
        return $this->whereOnPlan($memberships, $planKeys, $this->days->today());
    }

    /**
     * The plan the term beginning on a day is billed at: the plan on that day.
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $termStartsOn  The term's first day, `Y-m-d` in the organization's time zone.
     */
    #[\Override]
    public function getPlan(Membership $membership, string $termStartsOn): Plan
    {
        return $this->on($membership, $termStartsOn);
    }

    /**
     * The plans the terms of some memberships are billed at, in two statements: their plans over time, and
     * every plan those name. The plan of a term is the plan on the day it begins, as {@see getPlan()} reads it.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return \Closure(Membership, string): Plan Given one of the memberships and a term's first day, `Y-m-d`.
     */
    #[\Override]
    public function getPlanResolver(array $memberships): \Closure
    {
        $timelines = $this->timelines($memberships);
        $keys = [];
        foreach ($timelines as $timeline) {
            foreach ($timeline as $entry) {
                $keys[$entry['planKey']] = true;
            }
        }
        $plans = $keys === [] ? [] : Plan::query()->whereIn('id', array_keys($keys))->get()->keyBy('id')->all();

        return static function (Membership $membership, string $termStartsOn) use ($timelines, $plans): Plan {
            $timeline = $timelines[$membership->id] ?? throw new \LogicException('The plans of a membership are read before its terms are asked of.');

            return $plans[self::keyOn($timeline, $termStartsOn)] ?? throw (new ModelNotFoundException)->setModel(Plan::class, [self::keyOn($timeline, $termStartsOn)]);
        };
    }

    /**
     * The plan a membership is on, on a day.
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $day  The day, `Y-m-d`.
     */
    public function on(Membership $membership, string $day): Plan
    {
        return Plan::query()->whereKey($this->keysOn([$membership], $day)[$membership->id])->firstOrFail();
    }

    /**
     * The plan each of some memberships is on, on a day, by the membership's row key.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @param  string  $day  The day, `Y-m-d`.
     * @return array<int, Plan>
     */
    public function plansOn(array $memberships, string $day): array
    {
        $keys = $this->keysOn($memberships, $day);
        $plans = Plan::query()->whereIn('id', array_values(array_unique($keys)))->get()->keyBy('id');
        $answer = [];
        foreach ($keys as $membershipKey => $planKey) {
            /** @var Plan $plan */
            $plan = $plans[$planKey];
            $answer[$membershipKey] = $plan;
        }

        return $answer;
    }

    /**
     * The row key of the plan each of some memberships is on, on a day, by the membership's row key.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @param  string  $day  The day, `Y-m-d`.
     * @return array<int, int>
     */
    public function keysOn(array $memberships, string $day): array
    {
        $keys = [];
        foreach ($this->timelines($memberships) as $membershipKey => $timeline) {
            $keys[$membershipKey] = self::keyOn($timeline, $day);
        }

        return $keys;
    }

    /**
     * The row key of the plan each of some memberships was on at a moment, by the membership's row key: the
     * plan on that moment's day in the organization's time zone.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @param  \DateTimeInterface  $at  The moment.
     * @return array<int, int>
     */
    public function keysAt(array $memberships, \DateTimeInterface $at): array
    {
        return $this->keysOn($memberships, $this->days->dayOf($at));
    }

    /**
     * Each membership's plans over time, by its row key: the plan it was opened on, from no day, then each
     * change in effect from its day, the oldest first.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return array<int, non-empty-list<array{from: ?string, planKey: int}>>
     */
    public function timelines(array $memberships): array
    {
        if ($memberships === []) {
            return [];
        }
        $timelines = [];
        foreach ($memberships as $membership) {
            $timelines[$membership->id] = [['from' => null, 'planKey' => $membership->plan_id]];
        }
        $changes = MembershipPlanChange::query()->whereIn('membership_id', array_keys($timelines))
            ->whereIn('state', array_map(static fn (PlanChangeState $state): string => $state->value, self::IN_EFFECT))
            ->orderBy('effective_on')->orderBy('id')->get();
        foreach ($changes as $change) {
            $timelines[$change->membership_id][] = ['from' => $change->effective_on, 'planKey' => $change->to_plan_id];
        }

        return $timelines;
    }

    /**
     * The plan of a timeline on a day: the latest entry that began on or before it.
     *
     * @param  non-empty-list<array{from: ?string, planKey: int}>  $timeline  The plans over time, the oldest first.
     * @param  string  $day  The day, `Y-m-d`.
     */
    public static function keyOn(array $timeline, string $day): int
    {
        $key = $timeline[0]['planKey'];
        foreach ($timeline as $entry) {
            if ($entry['from'] === null || $entry['from'] <= $day) {
                $key = $entry['planKey'];
            }
        }

        return $key;
    }

    /**
     * Keep a query of memberships to those on some plans on a day.
     *
     * @param  Builder<Membership>  $memberships  The query, of the table `memberships` under its own name.
     * @param  list<int>|Builder<Plan>  $planKeys  The plans' row keys, or a query that selects them.
     * @param  string  $day  The day, `Y-m-d`.
     * @return Builder<Membership>
     */
    public function whereOnPlan(Builder $memberships, array|Builder $planKeys, string $day): Builder
    {
        $keys = is_array($planKeys) ? $planKeys : [];
        if (! is_array($planKeys)) {
            foreach ($planKeys->pluck('id')->all() as $key) {
                if (is_int($key)) {
                    $keys[] = $key;
                }
            }
        }

        return $memberships->whereRaw(self::PLAN_ON_DAY.' = any(?::bigint[])', [$day, '{'.implode(',', $keys).'}']);
    }

    /**
     * A query of the memberships with a change to a plan waiting to take effect, by their row keys.
     *
     * @param  Plan  $plan  The plan.
     * @return Builder<MembershipPlanChange>
     */
    public function movingTo(Plan $plan): Builder
    {
        $today = $this->days->today();

        return MembershipPlanChange::query()->select('membership_id')->where('to_plan_id', $plan->id)
            ->where(static fn (Builder $waiting): Builder => $waiting->where('state', PlanChangeState::Pending->value)
                ->orWhere(static fn (Builder $scheduled): Builder => $scheduled->where('state', PlanChangeState::Scheduled->value)->where('effective_on', '>', $today)));
    }

    /**
     * The change waiting to take effect for each of some memberships, by its row key: one pending its charge,
     * or one scheduled for a day after today. A membership with none is left out.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @param  string  $today  Today, `Y-m-d`.
     * @return array<int, MembershipPlanChange>
     */
    public function waiting(array $memberships, string $today): array
    {
        if ($memberships === []) {
            return [];
        }
        $waiting = [];
        $changes = MembershipPlanChange::query()->whereIn('membership_id', array_map(static fn (Membership $membership): int => $membership->id, $memberships))
            ->whereIn('state', [PlanChangeState::Pending->value, PlanChangeState::Scheduled->value])->orderBy('id')->get();
        foreach ($changes as $change) {
            if ($change->state === PlanChangeState::Pending || $change->effective_on > $today) {
                $waiting[$change->membership_id] = $change;
            }
        }

        return $waiting;
    }

    /**
     * Everything an answer about some changes names, in their order.
     *
     * @param  list<MembershipPlanChange>  $changes  The changes.
     * @return list<PlanChangeView>
     */
    public function views(array $changes): array
    {
        if ($changes === []) {
            return [];
        }
        $memberships = Membership::query()->whereIn('id', array_map(static fn (MembershipPlanChange $change): int => $change->membership_id, $changes))->get()->keyBy('id');
        $plans = Plan::query()->whereIn('id', array_merge(...array_map(static fn (MembershipPlanChange $change): array => [$change->from_plan_id, $change->to_plan_id], $changes)))->get()->keyBy('id');
        $invoices = Invoice::query()->whereIn('id', array_values(array_filter(array_map(static fn (MembershipPlanChange $change): ?int => $change->invoice_id, $changes))))->pluck('public_id', 'id');
        $charges = Charge::query()->whereIn('id', array_values(array_filter(array_map(static fn (MembershipPlanChange $change): ?int => $change->charge_id, $changes))))->pluck('public_id', 'id');
        $views = [];
        foreach ($changes as $change) {
            /** @var Membership $membership */
            $membership = $memberships[$change->membership_id];
            /** @var Plan $from */
            $from = $plans[$change->from_plan_id];
            /** @var Plan $to */
            $to = $plans[$change->to_plan_id];
            $views[] = new PlanChangeView(
                $change,
                $membership->publicId(),
                $from,
                $to,
                $change->invoice_id === null ? null : self::idOf($invoices->get($change->invoice_id)),
                $change->charge_id === null ? null : self::idOf($charges->get($change->charge_id)),
                Person::query()->whereKey($membership->personKey())->firstOrFail()->publicId(),
            );
        }

        return $views;
    }

    /**
     * A public id read from its column.
     *
     * @param  string|null  $value  The column's value as a collection holds it: a string, or null for a row gone.
     *
     * @throws \LogicException When it is not a public id, which a stored record always has.
     */
    private static function idOf(mixed $value): PublicId
    {
        $id = is_string($value) ? PublicId::fromText($value) : null;
        if (! $id instanceof PublicId) {
            throw new \LogicException('A stored record always has a public id.');
        }

        return $id;
    }
}
