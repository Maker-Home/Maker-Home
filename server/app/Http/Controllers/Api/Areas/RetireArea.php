<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Areas;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Areas\RetireAreaRequest;
use App\Http\Resources\Areas\AccessArea;
use App\Models\Areas\Area as AreaRecord;
use App\Services\Areas\Areas;
use App\Services\Areas\RetireMoves;
use App\Services\Places\NamedPlaces;
use App\Services\Places\PlaceAnswers;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Retire an area (docs/design.md ACC-29): it is kept, since the access record names it, and read and
 * listed, and takes no change. An admin presses Delete on the area's page or the Areas page. Where areas,
 * tools or hardware are inside it, the call names the area that takes them, and they move there in the
 * same act, each as a move made by hand. That area is asked for as well as the one retired, so an area's
 * steward moves things only within their own area. Nobody moves through retiring what they could not move
 * by itself: each type of thing that moves asks what moving one of it by hand asks, its permission for
 * each record and for the area that takes them, and its reauthentication, so a retiring that moves
 * hardware asks a recent reauthentication and one that moves none asks none. An area retired already is
 * answered as it is, and nothing moves.
 */
final readonly class RetireArea
{
    /**
     * @param  Areas  $areas  The areas.
     * @param  NamedPlaces  $places  The area that takes what is inside.
     * @param  RetireMoves  $moves  Whether the caller may move what is inside.
     * @param  PlaceAnswers  $answers  The area's answer.
     */
    public function __construct(
        private Areas $areas,
        private NamedPlaces $places,
        private RetireMoves $moves,
        private PlaceAnswers $answers,
    ) {}

    /**
     * Retire it.
     *
     * @param  RetireAreaRequest  $request  The area that takes what is inside, if any.
     * @param  AreaRecord  $areaId  The area the path named.
     * @return AccessArea|Refusal A refusal with code `stillInUse` where something is inside it and no
     *                            area takes it, `unknownReference` for an area to take it not found, the
     *                            area itself or inside it, `parentNotAllowed` where an area inside would
     *                            then be too deep, or `locationFull` where the hardware would be too much
     *                            for the area that takes it, `permissionMissing` for a type of thing
     *                            inside the caller may not move, or `reauthenticationNeeded` where moving
     *                            it asks one not given.
     */
    public function __invoke(RetireAreaRequest $request, AreaRecord $areaId): AccessArea|Refusal
    {
        $caller = Caller::of($request);
        $moveTo = null;
        if ($request->moveTo() !== null && $areaId->retired_at === null) {
            $this->areas->lockTree();
            $moveTo = $this->places->area($caller, Permission::AccessAreaManage, $request->moveTo(), 'moveTo');
            if ($moveTo instanceof Refusal) {
                return $moveTo;
            }
        }
        $area = $this->areas->retire($areaId, $moveTo, $moveTo === null ? null : $this->moves->check($caller, $areaId, $moveTo));

        return $area instanceof Refusal ? $area : $this->answers->area($area, $caller);
    }
}
