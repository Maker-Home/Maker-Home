<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Areas;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Areas\CreateAreaRequest;
use App\Http\Resources\Areas\AccessArea;
use App\Services\Areas\Areas;
use App\Services\Places\NamedPlaces;
use App\Services\Places\PlaceResources;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Make an area (docs/design.md ACC-29, D284, D285): its name, the area it goes inside if wanted, and its
 * own address if wanted. An admin presses Add area on the Areas page. An area's steward makes areas
 * inside their own area alone: an area they may not reach is refused exactly as one that does not exist is refused them, and an
 * area at the top, a building or a site, is a system admin's to make. A repeat with the same idempotency
 * key is answered with the first answer and makes nothing. The new area starts with each age band's
 * default line, the setting ageBandDefaultLines.
 */
final readonly class CreateArea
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
     * Make it.
     *
     * @param  CreateAreaRequest  $request  Its name, the area it goes inside and its address.
     * @return AccessArea|Refusal A refusal with code `unknownReference` for a parent not found,
     *                            `parentNotAllowed` for a parent on the last level, or `permissionMissing`
     *                            for the top, from a caller who may make areas only inside some.
     */
    public function __invoke(CreateAreaRequest $request): AccessArea|Refusal
    {
        $caller = Caller::of($request);
        if ($request->parentId() !== null) {
            $this->areas->lockTree();
        }
        $parent = $this->places->areaOrNone($caller, Permission::AccessAreaCreate, $request->parentId(), 'parentId');
        if ($parent instanceof Refusal) {
            return $parent;
        }
        $area = $this->areas->create($request->name(), $parent, $request->address());

        return $area instanceof Refusal ? $area : $this->resources->area($area, $caller);
    }
}
