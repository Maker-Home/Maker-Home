<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Areas;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Areas\CreateAreaRequest;
use App\Http\Resources\Areas\AccessArea;
use App\Services\Areas\Areas;
use App\Services\Shops\NamedPlaces;
use App\Services\Shops\PlaceAnswers;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Make an area (docs/design.md ACC-29): its name, the shop it belongs to if wanted, and whether it is an
 * outside door of the building. An admin presses Add area on the Areas page. A shop steward makes areas
 * in their own shop alone: a shop they may not reach is answered as one that does not exist, and an area
 * that names no shop, such as the front door, is a system admin's to make. A repeat with the same idempotency key is answered
 * with the first answer and makes nothing.
 */
final readonly class CreateArea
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
     * Make it.
     *
     * @param  CreateAreaRequest  $request  Its name, its shop and whether it is an outside door.
     * @return AccessArea|Refusal A refusal with code `unknownReference` for a shop not found, or
     *                            `permissionMissing` for no shop, from a caller who may make areas only in
     *                            some shops.
     */
    public function __invoke(CreateAreaRequest $request): AccessArea|Refusal
    {
        $caller = Caller::of($request);
        $shop = $this->places->shop($caller, Permission::AccessAreaManage, $request->shopId(), 'shopId');
        if ($shop instanceof Refusal) {
            return $shop;
        }

        return $this->answers->area($this->areas->create($request->name(), $shop, $request->outsideDoor()), $caller);
    }
}
