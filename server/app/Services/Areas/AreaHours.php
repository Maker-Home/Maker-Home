<?php

declare(strict_types=1);

namespace App\Services\Areas;

use App\Models\Areas\Area;
use App\Models\Areas\AreaHoursPeriod;
use App\Support\Api\StandardRefusals;
use App\Support\Hours\PeriodRows;
use App\Support\Hours\WeeklyHours;
use App\Support\Hours\WeeklyPeriod;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The weekly hours of areas (ACC-16): the one writer of an area's hours, and the one reading of them.
 *
 * The hours are set whole, and an area with none is open at every hour, so no periods clear them. Setting
 * takes the area's row for update, so two settings take turns, and changes nothing of the area's own row;
 * each change is a change of a record, in the audit trail. What the hours mean at a moment is the access
 * decision's to say, and nothing is copied down to the areas inside (P6).
 */
final readonly class AreaHours
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     */
    public function __construct(private ConnectionResolverInterface $connections) {}

    /**
     * Set an area's weekly hours, whole; none for every hour.
     *
     * @return Area|Refusal The area as it now stands, or a refusal with code `notFound` for an area that is
     *                      retired.
     */
    public function set(Area $area, WeeklyHours $hours): Area|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($area, $hours): Area|Refusal {
            $locked = Area::query()->whereKey($area->id)->lockForUpdate()->first();
            if ($locked === null || $locked->retired_at !== null) {
                return StandardRefusals::notFound();
            }
            PeriodRows::replace(
                AreaHoursPeriod::query()->where('area_id', $locked->id)->orderBy('id')->lockForUpdate()->get()->all(),
                $hours,
                static fn (WeeklyPeriod $period): AreaHoursPeriod => new AreaHoursPeriod(['area_id' => $locked->id, 'day_of_week' => $period->dayOfWeek, 'opens_minute' => $period->opensMinute, 'closes_minute' => $period->closesMinute]),
            );

            return $locked;
        });
    }

    /**
     * The weekly hours of each of some areas, read in one statement however many areas.
     *
     * @param  list<int>  $areaKeys  The areas' row keys.
     * @return array<int, WeeklyHours> By the area's row key; an area open at every hour is left out.
     */
    public function ofAreas(array $areaKeys): array
    {
        $keys = array_values(array_unique($areaKeys));
        if ($keys === []) {
            return [];
        }
        $periods = [];
        foreach (AreaHoursPeriod::query()->whereIn('area_id', $keys)->get()->all() as $row) {
            $periods[$row->area_id][] = $row->period();
        }

        return array_map(WeeklyHours::of(...), $periods);
    }
}
