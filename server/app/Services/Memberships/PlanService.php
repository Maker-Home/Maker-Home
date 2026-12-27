<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\People\HouseholdRepository;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Memberships\MembershipStatus;
use App\Http\Middleware\ResolveInputIds;
use App\Jobs\Memberships\StartFirstTermsOfPlan;
use App\Models\Certifications\Certification;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\Memberships\PlanGracePeriod;
use App\Models\People\Household;
use App\Models\Programs\Program;
use App\Services\Joining\MembershipJoins;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\Hours\WeeklyHours;
use App\Support\Memberships\Money;
use App\Support\Memberships\NewPlan;
use App\Support\Memberships\PlanChange;
use App\Support\Memberships\PlanRefused;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The one writer of plans (MEM-2, MEM-3, MEM-17); who may make or change one is the permission function's
 * (PRM-3), and each change is audited.
 *
 * A grace period is kept with the day it began to apply: a plan is made with today as that day, and a change
 * of the grace keeps the one it replaces as a {@see PlanGracePeriod} and starts the new one today, so
 * standing for a day before the change still reads the grace that held then. A price is never below
 * nothing. A change of how many people a plan covers is refused below the people of the largest household a
 * membership on it that has not ended covers now; the change takes the plan's row for update, and opening a
 * membership reads it under a shared lock, so the two take turns. The areas a plan grants and its hours are
 * facts of the plan, each given whole where sent, written by {@see PlanAccessLimits} in the same
 * transaction and under the same lock as its other facts, each a line of its own in the audit trail; one
 * refusal of any part writes nothing, and a change judges only what it sends. A plan may name the program
 * its first term starts after (MEM-24): a program not retired that grants a certification, kept when it is
 * retired.
 */
final readonly class PlanService
{
    /** The field that names the program a plan's first term starts after. */
    public const string FIRST_TERM_PROGRAM_FIELD = 'firstTermStartsAfterProgramId';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  CursorPager  $pager  Pages the list.
     * @param  MembershipDays  $days  Today, in the organization's days.
     * @param  HouseholdRepository  $households  Who is in a household a plan covers.
     * @param  MembershipStatusService  $statuses  Which memberships on a plan have ended.
     * @param  MembershipPlans  $plans  Which memberships are on a plan today, or are to move to it.
     * @param  PlanAccessLimits  $limits  Writes the areas a plan grants and its hours.
     * @param  Dispatcher  $jobs  Pushes the start of the first terms that waited for a program the plan has cleared.
     * @param  SettingsReader  $settings  The organization's currency, which every price is in.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private CursorPager $pager,
        private MembershipDays $days,
        private HouseholdRepository $households,
        private MembershipStatusService $statuses,
        private MembershipPlans $plans,
        private PlanAccessLimits $limits,
        private Dispatcher $jobs,
        private SettingsReader $settings,
    ) {}

    /**
     * Make a plan, its grace applying from today, with the areas it grants and its hours. The caller has its
     * actor set.
     *
     * @return Plan|Refusal A refusal with code `invalidArgument` naming `price` for a price below nothing,
     *                      `currencyRefused` naming `price` for a price in another currency than the
     *                      organization's, or as {@see PlanAccessLimits::areasRefused()} and {@see PlanAccessLimits::writeAreas()}
     *                      give one; no plan is made.
     */
    public function create(NewPlan $plan): Plan|Refusal
    {
        $refusal = $this->priceRefusal($plan->price) ?? $this->limits->areasRefused($plan->areaIds);
        if ($refusal !== null) {
            return $refusal;
        }
        $program = self::firstTermProgram($plan->firstTermProgramId, null);
        if ($program instanceof Refusal) {
            return $program;
        }

        return $this->refusedInside(fn (): Plan => $this->connections->connection()->transaction(function () use ($plan, $program): Plan {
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
                'first_term_program_id' => $program?->id,
            ]);
            $record->save();
            $this->writeLimits($record, $plan->areaIds, $plan->hours);

            return $record;
        }));
    }

    /**
     * Change a plan: each fact given, and nothing else, the areas and the hours among them. A change that
     * changes nothing writes nothing. The caller has its actor set.
     *
     * @param  Plan  $plan  The plan; it is given the stored values after the change.
     * @return Plan|Refusal A refusal: `invalidArgument` naming `price` for a price below nothing,
     *                      `currencyRefused` naming `price` for a price in another currency than the
     *                      organization's, `stillDependedOn` naming `peopleCovered` for fewer people than a household a
     *                      membership on it covers, or as {@see PlanAccessLimits::areasRefused()} and
     *                      {@see PlanAccessLimits::writeAreas()} give one; nothing is changed.
     */
    public function change(Plan $plan, PlanChange $change): Plan|Refusal
    {
        $refusal = ($change->price === null ? null : $this->priceRefusal($change->price))
            ?? ($change->areaIds === null ? null : $this->limits->areasRefused($change->areaIds));
        if ($refusal !== null) {
            return $refusal;
        }
        $program = $change->changesFirstTermProgram ? self::firstTermProgram($change->firstTermProgramId, $plan) : null;
        if ($program instanceof Refusal) {
            return $program;
        }

        return $this->refusedInside(fn (): Plan => $this->connections->connection()->transaction(function () use ($plan, $change, $program): Plan {
            $stored = Plan::query()->whereKey($plan->id)->lockForUpdate()->firstOrFail();
            if ($change->peopleCovered !== null && $change->peopleCovered < $stored->people_covered) {
                $largest = $this->largestHouseholdCovered($stored);
                if ($change->peopleCovered < $largest) {
                    throw new PlanRefused(new Refusal(RefusalCode::StillDependedOn, "A membership on this plan covers a household of {$largest}, so the plan covers at least {$largest}.", "peopleCovered {$change->peopleCovered} is below the {$largest} people of a household a membership on the plan covers (MEM-2).", ['peopleCovered' => "At least {$largest}."]));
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
            $programCleared = $change->changesFirstTermProgram && $program === null && $stored->first_term_program_id !== null;
            if ($change->changesFirstTermProgram) {
                $stored->first_term_program_id = $program?->id;
            }
            if ($stored->isDirty('grace_period_seconds')) {
                (new PlanGracePeriod(['plan_id' => $stored->id, 'grace_period_seconds' => $graceBefore, 'applies_from' => $graceFrom]))->save();
                $stored->grace_applies_from = $this->days->today();
            }
            if ($stored->isDirty()) {
                $stored->save();
            }
            $this->writeLimits($stored, $change->areaIds, $change->hours);
            if ($programCleared) {
                // A plan that names no program counts as completed, so the terms that waited for it start today (MEM-24).
                $this->jobs->dispatch(new StartFirstTermsOfPlan($stored->public_id, $this->days->today()));
            }
            $plan->setRawAttributes($stored->getAttributes(), true);

            return $plan;
        }));
    }

    /**
     * Write the areas a plan grants and its hours, each where given, inside the transaction that holds the
     * plan's row. A refusal of the areas is thrown, so the transaction undoes what it wrote before.
     *
     * @param  Plan  $plan  The plan, its row held.
     * @param  ?list<string>  $areaIds  The areas' public ids, whole; null to leave them.
     * @param  ?WeeklyHours  $hours  The hours, whole; null to leave them.
     *
     * @throws PlanRefused When an area is refused.
     */
    private function writeLimits(Plan $plan, ?array $areaIds, ?WeeklyHours $hours): void
    {
        if ($areaIds !== null) {
            $refused = $this->limits->writeAreas($plan, $areaIds);
            if ($refused !== null) {
                throw new PlanRefused($refused);
            }
        }
        if ($hours !== null) {
            $this->limits->writeHours($plan, $hours);
        }
    }

    /**
     * Run a write whose refusal is thrown from inside its transaction, and answer that refusal.
     *
     * @param  \Closure(): Plan  $write  The write, its transaction included.
     */
    private function refusedInside(\Closure $write): Plan|Refusal
    {
        try {
            return $write();
        } catch (PlanRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * A plan by its public id, or null.
     */
    public function find(string $publicId): ?Plan
    {
        return Plan::query()->where('public_id', $publicId)->first();
    }

    /**
     * One page of the plans, the oldest first: every plan, or only those joined online, which the public
     * can buy and which need no approval (MEM-4).
     *
     * @param  bool  $joinedOnline  Whether only the plans joined online are listed ({@see PlanListVisibility::everyPlan()}).
     * @return Page<Plan>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(PageRequest $page, bool $joinedOnline = false): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->listQuery($joinedOnline);

        /** @var Page<Plan>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * A plan's neighbors in the list of plans as the caller is given it (ADM-1): the plans
     * before and after it, its place and the total, from the one query a page of the list reads.
     *
     * @param  bool  $joinedOnline  Whether only the plans joined online are listed ({@see PlanListVisibility::everyPlan()}).
     * @return Neighbors<Plan>
     */
    public function neighbors(Plan $plan, bool $joinedOnline): Neighbors
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->listQuery($joinedOnline);

        /** @var Neighbors<Plan> */
        return $this->pager->neighbors($query, $plan);
    }

    /**
     * The list of plans, as a page of it and a plan's neighbors both read it: the oldest first by row key,
     * which holds no null and makes the order total; every plan, or only those joined online
     * ({@see MembershipJoins::joinsOnline()} says the same of one plan).
     *
     * @param  bool  $joinedOnline  Whether only the plans joined online are listed.
     * @return Builder<Plan>
     */
    private function listQuery(bool $joinedOnline): Builder
    {
        $query = Plan::query()->orderBy('id');
        if ($joinedOnline) {
            $query->where('public_can_buy', true)->where('needs_approval', false);
        }

        return $query;
    }

    /**
     * How many people the largest household covered now by a membership on a plan that has not ended
     * holds, or by one scheduled to move to the plan; 0 where none covers one.
     */
    private function largestHouseholdCovered(Plan $plan): int
    {
        /** @var list<Membership> $memberships */
        $memberships = array_values(Membership::query()->whereNotNull('household_id')
            ->where(fn (Builder $onPlan): Builder => $this->plans->whereOnPlanNow($onPlan, [$plan->id])->orWhereIn('id', $this->plans->movingTo($plan)))
            ->orderBy('id')->get()->all());
        $statuses = $this->statuses->getOwnStatusesAt($memberships, $this->days->now());
        $largest = 0;
        foreach ($memberships as $membership) {
            if ($statuses[$membership->id] === MembershipStatus::Ended) {
                continue;
            }
            $household = Household::query()->whereKey($membership->household_id)->first();
            if ($household !== null) {
                $largest = max($largest, count($this->households->getPeople($household)));
            }
        }

        return $largest;
    }

    /**
     * The program a plan's first term is to start after, as sent (MEM-24): a program not retired, or the one the
     * plan names already, retired or not, that grants a certification not deleted, since completing a program is
     * holding what it grants.
     *
     * @param  ?string  $programId  The program's public id as sent; null for none.
     * @param  ?Plan  $plan  The plan changed; null for one being made.
     * @return Program|Refusal|null Null for none. A refusal with code `unknownReference` naming the field for an id
     *                              that is no program, or a retired program the plan does not name; `programGrantsNothing`
     *                              for a program that grants no certification.
     */
    private static function firstTermProgram(?string $programId, ?Plan $plan): Program|Refusal|null
    {
        if ($programId === null) {
            return null;
        }
        $program = Program::query()->where('public_id', $programId)->first();
        if ($program === null || ($program->retired_at !== null && $program->id !== $plan?->first_term_program_id)) {
            return ResolveInputIds::unknown(self::FIRST_TERM_PROGRAM_FIELD);
        }
        if (! Certification::query()->where('program_id', $program->id)->whereNull('retired_at')->exists()) {
            return new Refusal(
                RefusalCode::ProgramGrantsNothing,
                'A first term can\'t start after a program that grants no certification, since nobody could complete it.',
                'firstTermStartsAfterProgramId names a program that grants a certification not deleted (MEM-24).',
                [self::FIRST_TERM_PROGRAM_FIELD => 'The program grants no certification.'],
            );
        }

        return $program;
    }

    /**
     * The refusal of a price below nothing, or in another currency than the organization's, if it is one.
     *
     * @param  Money  $price  The price sent.
     */
    private function priceRefusal(Money $price): ?Refusal
    {
        $currency = $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY);
        if ($price->currency !== $currency) {
            return new Refusal(RefusalCode::CurrencyRefused, "Prices here are in {$currency}.", "price is in {$price->currency}; the organization charges in {$currency}.", ['price' => "Prices here are in {$currency}."]);
        }

        return $price->amount < 0 ? StandardRefusals::invalidArgument(['price' => 'A price is zero or more.']) : null;
    }
}
