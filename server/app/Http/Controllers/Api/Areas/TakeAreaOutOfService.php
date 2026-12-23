<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Areas;

use App\Http\Requests\Places\OutOfServiceMarkRequest;
use App\Http\Resources\Areas\AccessArea;
use App\Models\Areas\Area as AreaRecord;
use App\Services\Areas\Areas;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Places\PlaceResources;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Take an area out of service with a reason (ACC-12): from now on every access check from hardware located
 * at it is refused with `outOfService`, and that hardware reads the reason in its own state.
 *
 * Sent again, it replaces the reason and keeps when the mark was made. A retired area takes no mark. An
 * integration key given the permission marks it too, and the mark records the key as who made it (API-22);
 * where the database does not keep the key, a key is refused as unavailable.
 */
final readonly class TakeAreaOutOfService
{
    /**
     * @param  Areas  $areas  The areas.
     * @param  ActedByCaller  $actors  Who marks it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether the record keeps the key.
     * @param  PlaceResources  $resources  The area's answer.
     */
    public function __construct(
        private Areas $areas,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
        private PlaceResources $resources,
    ) {}

    /**
     * @return AccessArea|Refusal A refusal: `unavailable` for a key where the database does not keep it; `notFound` for an area that is retired.
     */
    public function __invoke(OutOfServiceMarkRequest $request, AreaRecord $areaId): AccessArea|Refusal
    {
        $caller = Caller::of($request);
        $by = $this->actors->of($caller);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'take areas out of service', ['areas.out_of_service_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $area = $this->areas->takeOutOfService($areaId, $request->reason(), $by);

        return $area instanceof Refusal ? $area : $this->resources->area($area, $caller);
    }
}
