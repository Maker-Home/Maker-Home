<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Areas;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Areas\RetireAreaRequest;
use App\Http\Resources\Areas\AccessArea;
use App\Models\Areas\Area as AreaRecord;
use App\Services\Areas\Areas;
use App\Services\Areas\RetireMoves;
use App\Services\Areas\RetireUseMoves;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\Places\NamedPlaces;
use App\Services\Places\PlaceResources;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Retire an area (docs/design.md ACC-29, EVT-25): it is kept, since the access record and past sessions name
 * it, and read and listed, and takes no change. An admin presses Delete on the area's page or the Areas
 * page. Where anything uses it, the call names the area that takes it, and in the same act the areas, tools
 * and hardware inside it move there, its coming sessions are held there, the access of coming sessions and of
 * programs opens it in its place, its certifications belong to that area, and it takes the retired area's
 * stricter age lines, each as a move made by hand. A coming session moved to a time that area is held is
 * answered `areaClash`, and saved when the call says to save it anyway. That area is asked for as well as
 * the one retired, so an area's steward moves things only within their own area. Nobody moves through
 * retiring what they could not move by itself: each type of thing that moves asks what moving one of it by
 * hand asks, its permission for each record and for the area that takes them, and its reauthentication, so
 * a retiring that moves hardware or a certification asks a recent reauthentication and one that moves
 * neither asks none. An area retired already is answered as it is, and nothing moves.
 */
final readonly class RetireArea
{
    /**
     * @param  Areas  $areas  The areas.
     * @param  NamedPlaces  $places  The area that takes what is inside.
     * @param  RetireMoves  $moves  Whether the caller may move what is inside.
     * @param  PlaceResources  $resources  The area's answer.
     * @param  ActedByCaller  $actors  Who retires it, as a change of a certification moved asks.
     * @param  RetireUseMoves  $uses  Moves the sessions, the access, the certifications and the age lines that use it.
     */
    public function __construct(
        private Areas $areas,
        private NamedPlaces $places,
        private RetireMoves $moves,
        private PlaceResources $resources,
        private ActedByCaller $actors,
        private RetireUseMoves $uses,
    ) {}

    /**
     * Retire it.
     *
     * @param  RetireAreaRequest  $request  The area that takes what is inside, if any.
     * @param  AreaRecord  $areaId  The area the path named.
     * @return AccessArea|Refusal A refusal with code `stillInUse` where something uses it and no area
     *                            takes it, `unknownReference` for an area to take it not found, the area
     *                            itself or inside it, `parentNotAllowed` where an area inside would then
     *                            be too deep, `locationFull` where the hardware would be too much for the
     *                            area that takes it, `areaClash` for a coming session moved to a time that
     *                            area is held, `permissionMissing` for a type of thing the caller may not
     *                            move, or `reauthenticationNeeded` where moving it asks one not given.
     */
    public function __invoke(RetireAreaRequest $request, AreaRecord $areaId): AccessArea|Refusal
    {
        $caller = Caller::of($request);
        $moveTo = null;
        if ($request->moveTo() !== null && $areaId->retired_at === null) {
            $this->areas->lockTree();
            $moveTo = $this->places->area($caller, Permission::AccessAreaDelete, $request->moveTo(), 'moveTo');
            if ($moveTo instanceof Refusal) {
                return $moveTo;
            }
        }
        $by = null;
        if ($moveTo !== null) {
            $by = $this->actors->of($caller);
            if ($by === null) {
                return StandardRefusals::noCredential();
            }
        }
        $area = $this->areas->retire($areaId, $moveTo, $moveTo === null ? null : $this->moves->check($caller, $areaId, $moveTo), $moveTo === null ? null : $this->uses->moves($request->allowDoubleBooking(), $by));

        return $area instanceof Refusal ? $area : $this->resources->area($area, $caller);
    }
}
