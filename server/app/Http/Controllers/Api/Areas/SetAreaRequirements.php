<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Areas;

use App\Http\Requests\Areas\SetAreaRequirementsRequest;
use App\Http\Resources\Areas\AccessArea;
use App\Models\Areas\Area;
use App\Services\Access\PlaceRequirements;
use App\Services\Places\PlaceResources;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Set what an area requires (docs/design.md CERT-2, ACC-2, ACC-30, MEM-5): the certifications attached to it,
 * sent whole, each saying whether the area marks it as required, and, where it is sent, its list of
 * requirements, whole: the agreements and the ID check a person must have to be in it or to use anything
 * inside it. From the next check on, a person comes into the area only holding one attached to it or to
 * anything inside it, and nobody comes in, or uses anything inside it, without each one marked required. An
 * admin presses Add or Remove in an area's Requires card. A retired area takes no list.
 */
final readonly class SetAreaRequirements
{
    /**
     * @param  PlaceRequirements  $requirements  What tools and areas require.
     * @param  PlaceResources  $resources  The area's answer.
     */
    public function __construct(
        private PlaceRequirements $requirements,
        private PlaceResources $resources,
    ) {}

    /**
     * Set it.
     *
     * @param  SetAreaRequirementsRequest  $request  The certifications, and the list of requirements where it is sent.
     * @param  Area  $areaId  The area the path named.
     * @return AccessArea|Refusal A refusal with code `unknownReference` for a certification not found or
     *                            deleted or an agreement not in use, or `notFound` for an area that is retired.
     */
    public function __invoke(SetAreaRequirementsRequest $request, Area $areaId): AccessArea|Refusal
    {
        $area = $this->requirements->setForArea($areaId, $request->certifications(), $request->requirements());

        return $area instanceof Refusal ? $area : $this->resources->area($area, Caller::of($request));
    }
}
