<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Areas;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Areas\ChangeAreaRequest;
use App\Http\Resources\Areas\AccessArea;
use App\Models\Areas\Area as AreaRecord;
use App\Services\Areas\Areas;
use App\Services\Places\NamedPlaces;
use App\Services\Places\PlaceResources;
use App\Support\Api\Caller;
use App\Support\Areas\AreaChange;
use App\Support\Refusal;

/**
 * Change an area (docs/design.md ACC-29, D284, D285): any of its name, the area it is inside and its own
 * address. An admin presses Edit on the Areas page. A new parent is asked for as well as the area, so an
 * area's steward moves an area only within their own, and never their own area itself, since every area
 * they reach is inside it; moving an area to the top is a system admin's alone. A retired area takes no
 * change.
 */
final readonly class ChangeArea
{
    /**
     * @param  Areas  $areas  The areas.
     * @param  NamedPlaces  $places  The area the body names.
     * @param  PlaceResources  $resources  The area's answer.
     */
    public function __construct(
        private Areas $areas,
        private NamedPlaces $places,
        private PlaceResources $resources,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangeAreaRequest  $request  What changes.
     * @param  AreaRecord  $areaId  The area the path named.
     * @return AccessArea|Refusal A refusal with code `unknownReference` for a parent not found,
     *                            `parentNotAllowed` for a parent the tree does not allow,
     *                            `permissionMissing` for the top from a caller who may change areas only
     *                            inside some, or `notFound` for an area that is retired.
     */
    public function __invoke(ChangeAreaRequest $request, AreaRecord $areaId): AccessArea|Refusal
    {
        $caller = Caller::of($request);
        $parent = null;
        if ($request->changesParent()) {
            $this->areas->lockTree();
            $parent = $this->places->areaOrNone($caller, Permission::AccessAreaEdit, $request->parentId(), 'parentId');
            if ($parent instanceof Refusal) {
                return $parent;
            }
        }
        $area = $this->areas->change($areaId, new AreaChange($request->name(), $request->changesParent(), $parent, $request->changesAddress(), $request->address()));

        return $area instanceof Refusal ? $area : $this->resources->area($area, $caller);
    }
}
