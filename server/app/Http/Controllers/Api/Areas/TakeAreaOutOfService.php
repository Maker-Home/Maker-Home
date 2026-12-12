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
 * Take an area out of service with a reason (docs/design.md ACC-12, R598): from now on every access
 * check from hardware located at it is refused with `outOfService`, and that hardware reads the reason
 * in its own state. Sent again, it replaces the reason and keeps when the mark was made. An admin presses
 * Take out of service on the Areas page or the area's page. A retired area takes no mark.
 *
 * An integration key given the permission marks it too, and the mark records the key as who made it
 * (API-22). Until the migration that keeps the key has run, a key is refused as unavailable.
 */
final readonly class TakeAreaOutOfService
{
    /**
     * @param  Areas  $areas  The areas.
     * @param  ActedByCaller  $actors  Who marks it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether the record keeps the key yet.
     * @param  PlaceResources  $resources  The area's answer.
     */
    public function __construct(
        private Areas $areas,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
        private PlaceResources $resources,
    ) {}

    /**
     * Mark it.
     *
     * @param  OutOfServiceMarkRequest  $request  The reason.
     * @param  AreaRecord  $areaId  The area the path named.
     * @return AccessArea|Refusal A refusal: `unavailable` for a key while the update that keeps it has not run; `notFound` for an area that is retired.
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
