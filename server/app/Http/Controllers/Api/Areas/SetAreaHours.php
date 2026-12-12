<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Areas;

use App\Http\Requests\Hours\SetHoursRequest;
use App\Http\Resources\Areas\AccessArea;
use App\Models\Areas\Area;
use App\Services\Areas\AreaHours;
use App\Services\Places\PlaceResources;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Set an area's weekly hours (docs/design.md ACC-16, PRM-13), sent whole: the periods it is open in, which
 * hold for everything inside it, every area and tool there. None is every hour. A retired area takes no
 * hours.
 */
final readonly class SetAreaHours
{
    /**
     * @param  AreaHours  $hours  The areas' hours.
     * @param  PlaceResources  $resources  The area's answer.
     */
    public function __construct(
        private AreaHours $hours,
        private PlaceResources $resources,
    ) {}

    /**
     * Set them.
     *
     * @param  SetHoursRequest  $request  The periods.
     * @param  Area  $areaId  The area the path named.
     * @return AccessArea|Refusal A refusal with code `invalidArgument` naming the period's field at fault for a time
     *                            not as `HH:MM`, a period that does not close after it opens, or two of one
     *                            day that overlap, or `notFound` for an area that is retired.
     */
    public function __invoke(SetHoursRequest $request, Area $areaId): AccessArea|Refusal
    {
        $hours = $request->hours();
        if ($hours instanceof Refusal) {
            return $hours;
        }
        $area = $this->hours->set($areaId, $hours);

        return $area instanceof Refusal ? $area : $this->resources->area($area, Caller::of($request));
    }
}
