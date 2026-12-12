<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Areas;

use App\Http\Resources\Areas\AccessArea;
use App\Models\Areas\Area as AreaRecord;
use App\Services\Areas\Areas;
use App\Services\Places\PlaceResources;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Return an area to service (docs/design.md ACC-12, R598, SEC-59): its mark is lifted, and the access check
 * from hardware located at it decides as before. An admin presses Return to service on the Areas page or
 * the area's page. It asks a recent reauthentication. An area in service is answered as it is.
 */
final readonly class ReturnAreaToService
{
    /**
     * @param  Areas  $areas  The areas.
     * @param  PlaceResources  $resources  The area's answer.
     */
    public function __construct(
        private Areas $areas,
        private PlaceResources $resources,
    ) {}

    /**
     * Lift the mark.
     *
     * @param  Request  $request  The call, which carries the caller.
     * @param  AreaRecord  $areaId  The area the path named.
     * @return AccessArea|Refusal A refusal with code `notFound` for an area that is retired.
     */
    public function __invoke(Request $request, AreaRecord $areaId): AccessArea|Refusal
    {
        $area = $this->areas->returnToService($areaId);

        return $area instanceof Refusal ? $area : $this->resources->area($area, Caller::of($request));
    }
}
