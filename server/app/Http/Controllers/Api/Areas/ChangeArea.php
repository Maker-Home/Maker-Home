<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Areas;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Areas\ChangeAreaRequest;
use App\Http\Resources\Areas\AccessArea;
use App\Models\Areas\Area as AreaRecord;
use App\Services\Areas\Areas;
use App\Services\Shops\NamedPlaces;
use App\Services\Shops\PlaceAnswers;
use App\Support\Api\Caller;
use App\Support\Areas\AreaChange;
use App\Support\Refusal;

/**
 * Change an area (docs/design.md ACC-29): any of its name, its shop and whether it is an outside door.
 * An admin presses Edit on the Areas page. A new shop is asked for as well as the area, so a shop steward
 * moves an area only within their own shop, and an area given no shop is a system admin's alone. A
 * retired area takes no change.
 */
final readonly class ChangeArea
{
    /**
     * @param  Areas  $areas  The areas.
     * @param  NamedPlaces  $places  The shop the body names.
     * @param  PlaceAnswers  $answers  The area's answer.
     */
    public function __construct(
        private Areas $areas,
        private NamedPlaces $places,
        private PlaceAnswers $answers,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangeAreaRequest  $request  What changes.
     * @param  AreaRecord  $areaId  The area the path named.
     * @return AccessArea|Refusal A refusal with code `unknownReference` for a shop not found,
     *                            `permissionMissing` for no shop from a caller who may change areas only in
     *                            some shops, or `notFound` for an area that is retired.
     */
    public function __invoke(ChangeAreaRequest $request, AreaRecord $areaId): AccessArea|Refusal
    {
        $caller = Caller::of($request);
        $shop = $request->changesShop() ? $this->places->shop($caller, Permission::AccessAreaManage, $request->shopId(), 'shopId') : null;
        if ($shop instanceof Refusal) {
            return $shop;
        }
        $area = $this->areas->change($areaId, new AreaChange($request->name(), $request->changesShop(), $shop, $request->outsideDoor()));

        return $area instanceof Refusal ? $area : $this->answers->area($area, $caller);
    }
}
