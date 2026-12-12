<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\Access\AccessPlans;
use App\Enums\Memberships\MembershipStatus;
use App\Models\Areas\Area;
use App\Models\Memberships\Membership;
use App\Support\Access\PlanGrant;
use App\Support\Areas\AreaChain;
use App\Support\Hours\WeeklyHours;
use App\Support\Memberships\PersonStatus;

/**
 * What a person's plans grant at a moment, for the access decision (docs/design.md MEM-3, ACC-16, ACC-2
 * step 4): for each membership that covers them then whose standing for them is good or grace, as their
 * standing already found it ({@see MembershipStatusService::getStatusAt()}), so nothing of it is read again, its plan
 * on the organization's day of the moment, the areas the plan grants, the areas above those, and the plan's
 * hours, each read where it is kept ({@see MembershipPlans}, {@see PlanAccessLimits}). A plan that grants no area grants every area. An area
 * granted and retired later is still granted, so a plan whose areas are all retired grants no area, never
 * every area; nothing is above a retired one, since nothing is reached through it. It decides nothing and
 * keeps nothing (P6), and its statements are the same in number however many memberships and areas.
 */
final readonly class MembershipAccessPlans implements AccessPlans
{
    /**
     * @param  MembershipPlans  $plans  The plan each membership is on, on a day.
     * @param  PlanAccessLimits  $limits  The areas each plan grants, and its hours.
     * @param  MembershipDays  $days  The organization's day of a moment.
     */
    public function __construct(
        private MembershipPlans $plans,
        private PlanAccessLimits $limits,
        private MembershipDays $days,
    ) {}

    /**
     * What each membership in good standing or grace that covers a person at a moment grants them.
     *
     * @param  PersonStatus  $status  Where the person stands at the moment, with each membership that covers them.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<PlanGrant>
     */
    #[\Override]
    public function listGrants(PersonStatus $status, \DateTimeImmutable $at): array
    {
        $covering = array_values(array_filter(
            $status->covering,
            static fn (array $one): bool => $one['status'] === MembershipStatus::Good || $one['status'] === MembershipStatus::Grace,
        ));
        if ($covering === []) {
            return [];
        }
        $onPlans = $this->plans->plansOn(array_map(static fn (array $one): Membership => $one['membership'], $covering), $this->days->dayOf($at));
        $plans = [];
        foreach ($onPlans as $plan) {
            $plans[$plan->id] = $plan;
        }
        $plans = array_values($plans);
        $granted = $this->limits->areasOf($plans);
        $hours = $this->limits->hoursOf($plans);
        $above = self::aboveOf($granted);
        $grants = [];
        foreach ($covering as ['membership' => $membership, 'status' => $own]) {
            $plan = $onPlans[$membership->id];
            $areas = $granted[$plan->id] ?? [];
            $grants[] = new PlanGrant(
                $own,
                $plan,
                array_map(static fn (Area $area): int => $area->id, $areas),
                $above[$plan->id] ?? [],
                $hours[$plan->id] ?? WeeklyHours::none(),
            );
        }

        return $grants;
    }

    /**
     * The row keys of every area above an area each plan grants that is not retired, read in one statement
     * for them all, and none where no area granted is in use.
     *
     * @param  array<int, list<Area>>  $granted  The areas each plan grants, by the plan's row key.
     * @return array<int, list<int>> By the plan's row key.
     */
    private static function aboveOf(array $granted): array
    {
        $inUse = [];
        foreach ($granted as $areas) {
            foreach ($areas as $area) {
                if ($area->retired_at === null) {
                    $inUse[$area->id] = $area;
                }
            }
        }
        if ($inUse === []) {
            return [];
        }
        $read = Area::above(array_values($inUse));
        $above = [];
        foreach ($granted as $planKey => $areas) {
            $keys = [];
            foreach ($areas as $area) {
                if ($area->retired_at !== null) {
                    continue;
                }
                foreach (array_slice(AreaChain::of($area, $read)->areas, 1) as $up) {
                    $keys[$up->id] = $up->id;
                }
            }
            $above[$planKey] = array_values($keys);
        }

        return $above;
    }
}
