<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Areas;

use App\Http\Requests\Places\SetAgeLinesRequest;
use App\Http\Resources\Areas\AccessArea;
use App\Models\Areas\Area;
use App\Services\Access\PlaceAgeLines;
use App\Services\Places\PlaceResources;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Set an area's age lines (docs/design.md AGE-4, PRM-13): for each age band, whether a person of it may
 * enter the area by themselves, only while their guardian is present, or not at all, sent whole. A band
 * with no line reads alone. A line on an area holds for everything inside it, every area and tool there,
 * wherever it is stricter than theirs. A retired area takes no lines.
 */
final readonly class SetAreaAgeLines
{
    /**
     * @param  PlaceAgeLines  $ageLines  The age lines of tools and areas.
     * @param  PlaceResources  $resources  The area's answer.
     */
    public function __construct(
        private PlaceAgeLines $ageLines,
        private PlaceResources $resources,
    ) {}

    /**
     * Set them.
     *
     * @param  SetAgeLinesRequest  $request  The lines.
     * @param  Area  $areaId  The area the path named.
     * @return AccessArea|Refusal A refusal with code `ageBandUnknown` for a line whose age starts no band,
     *                            `invalidArgument` for a band given two lines, `notFound` for an area that is retired, or `unavailable` before the update that adds age lines has run.
     */
    public function __invoke(SetAgeLinesRequest $request, Area $areaId): AccessArea|Refusal
    {
        $area = $this->ageLines->setForArea($areaId, $request->ageLines());

        return $area instanceof Refusal ? $area : $this->resources->area($area, Caller::of($request));
    }
}
