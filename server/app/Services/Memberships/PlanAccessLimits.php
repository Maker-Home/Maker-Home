<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Enums\Catalogue\RefusalCode;
use App\Models\Areas\Area;
use App\Models\Memberships\Plan;
use App\Models\Memberships\PlanArea;
use App\Models\Memberships\PlanHoursPeriod;
use App\Support\Hours\PeriodRows;
use App\Support\Hours\WeeklyHours;
use App\Support\Hours\WeeklyPeriod;
use App\Support\Refusal;

/**
 * The areas a plan grants and its weekly hours (docs/design.md MEM-3, ACC-16): the one place either is
 * written, as a fact of the plan that making or changing it gives ({@see PlanService}), and the one reading
 * of them. Who may set them is the permission function's, as for any change of a plan (PRM-2); each change
 * is a change of a record, in the audit trail, a line of its own beside the plan's.
 *
 * Both are set whole. A plan with no area grants every area, and a plan with no hours grants every hour, so
 * `[]` clears either. An area granted covers every area inside it and every tool in them. An area granted
 * and retired later stays granted and is read with its name, so a plan whose areas are all retired grants no
 * area, never every area. They are written under the plan's row, which the change holds for update, so two
 * changes take turns, and writing them changes nothing of the plan's own row. What either means at a moment
 * is the access decision's, which reads them here; nothing is worked out from them and kept (P6).
 */
final readonly class PlanAccessLimits
{
    /** The most areas one plan grants. */
    public const int MOST_AREAS = 25;

    /** The input field the areas are sent in, which a refusal names with each id's place in it. */
    public const string AREAS_FIELD = 'areaIds';

    /**
     * The refusal of areas as sent that no record need be read for, if there is one: more than
     * {@see MOST_AREAS}, or one given twice. Asked before the change's transaction opens.
     *
     * @param  list<string>  $areaIds  The areas' public ids, as sent.
     * @return ?Refusal A refusal with code `invalidArgument` naming `areaIds` or `areaIds.<its place>`; null where none.
     */
    public function areasRefused(array $areaIds): ?Refusal
    {
        if (count($areaIds) > self::MOST_AREAS) {
            return new Refusal(RefusalCode::InvalidArgument, 'Choose at most '.self::MOST_AREAS.' areas.', 'More than '.self::MOST_AREAS.' areaIds were sent.', [self::AREAS_FIELD => 'At most '.self::MOST_AREAS.' areas.']);
        }
        foreach ($areaIds as $place => $id) {
            if (array_search($id, $areaIds, true) !== $place) {
                return new Refusal(RefusalCode::InvalidArgument, 'An area is chosen twice. Choose it once.', "areaIds.{$place} is given before.", [self::AREAS_FIELD.'.'.$place => 'This area is chosen already.']);
            }
        }

        return null;
    }

    /**
     * Give a plan the areas it grants, whole: every id is found before anything is written, so a refusal
     * writes nothing. The caller holds the plan's row for update inside its transaction, has asked
     * {@see areasRefused()}, and has its actor set.
     *
     * @param  Plan  $plan  The plan, its row held.
     * @param  list<string>  $areaIds  The areas' public ids; none for every area.
     * @return ?Refusal A refusal with code `unknownReference` naming `areaIds.<its place>` for an id that is no
     *                  area, or a retired area the plan does not grant already; null where they were written.
     */
    public function writeAreas(Plan $plan, array $areaIds): ?Refusal
    {
        $rows = PlanArea::query()->where('plan_id', $plan->id)->orderBy('id')->lockForUpdate()->get()->all();
        $granted = array_map(static fn (PlanArea $row): int => $row->area_id, $rows);
        $found = [];
        if ($areaIds !== []) {
            foreach (Area::query()->whereIn('public_id', $areaIds)->get()->all() as $area) {
                $found[$area->public_id] = $area;
            }
        }
        $keys = [];
        foreach ($areaIds as $place => $id) {
            $area = $found[$id] ?? null;
            if ($area === null || ($area->retired_at !== null && ! in_array($area->id, $granted, true))) {
                return new Refusal(RefusalCode::UnknownReference, 'One of the areas is not there to choose. Choose another from the list.', "areaIds.{$place} names no area that is in use.", [self::AREAS_FIELD.'.'.$place => 'Choose another area.']);
            }
            $keys[$area->id] = true;
        }
        foreach ($rows as $row) {
            if (isset($keys[$row->area_id])) {
                unset($keys[$row->area_id]);

                continue;
            }
            $row->delete();
        }
        foreach (array_keys($keys) as $areaKey) {
            (new PlanArea(['plan_id' => $plan->id, 'area_id' => $areaKey]))->save();
        }

        return null;
    }

    /**
     * Give a plan its weekly hours, whole; the same hours write nothing. The caller holds the plan's row for
     * update inside its transaction and has its actor set.
     *
     * @param  Plan  $plan  The plan, its row held.
     * @param  WeeklyHours  $hours  The hours, checked; none for every hour.
     */
    public function writeHours(Plan $plan, WeeklyHours $hours): void
    {
        PeriodRows::replace(
            PlanHoursPeriod::query()->where('plan_id', $plan->id)->orderBy('id')->lockForUpdate()->get()->all(),
            $hours,
            static fn (WeeklyPeriod $period): PlanHoursPeriod => new PlanHoursPeriod(['plan_id' => $plan->id, 'day_of_week' => $period->dayOfWeek, 'opens_minute' => $period->opensMinute, 'closes_minute' => $period->closesMinute]),
        );
    }

    /**
     * The areas each of some plans grants, by name, retired ones among them, read in one statement however
     * many plans.
     *
     * @param  list<Plan>  $plans  The plans, saved.
     * @return array<int, list<Area>> By the plan's row key; a plan that grants every area has none.
     */
    public function areasOf(array $plans): array
    {
        $keys = array_values(array_unique(array_map(static fn (Plan $plan): int => $plan->id, $plans)));
        if ($keys === []) {
            return [];
        }
        $byPlan = [];
        $rows = Area::query()->join('plan_areas', 'plan_areas.area_id', '=', 'areas.id')
            ->whereIn('plan_areas.plan_id', $keys)
            ->orderBy('areas.name')->orderBy('areas.id')
            ->select(['areas.*', 'plan_areas.plan_id as granted_by_plan_id'])
            ->get()->all();
        foreach ($rows as $area) {
            $planKey = (int) $area->getAttribute('granted_by_plan_id');
            $area->offsetUnset('granted_by_plan_id');
            $byPlan[$planKey][] = $area;
        }

        return $byPlan;
    }

    /**
     * The weekly hours of each of some plans, read in one statement however many plans.
     *
     * @param  list<Plan>  $plans  The plans, saved.
     * @return array<int, WeeklyHours> By the plan's row key; none for a plan that grants every hour.
     */
    public function hoursOf(array $plans): array
    {
        $keys = array_values(array_unique(array_map(static fn (Plan $plan): int => $plan->id, $plans)));
        if ($keys === []) {
            return [];
        }
        $periods = [];
        foreach (PlanHoursPeriod::query()->whereIn('plan_id', $keys)->get()->all() as $row) {
            $periods[$row->plan_id][] = $row->period();
        }

        return array_map(WeeklyHours::of(...), $periods);
    }
}
