<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hardware;

use App\Http\Requests\Hardware\SetHardwareLocationRequest;
use App\Http\Resources\Hardware\Hardware;
use App\Models\Hardware\Hardware as HardwareRecord;
use App\Services\Hardware\HardwarePlaces;
use App\Services\Hardware\HardwareResources;
use App\Services\Hardware\HardwareService;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Locate a piece of hardware at a tool or an area (docs/design.md HW-5, SEC-59), in place of where it
 * was: what its key reaches follows it, and the key itself is not touched. An admin presses Move on the
 * Hardware page. It asks a recent reauthentication, and the permission both for the piece as it stands, which is the
 * place it leaves, and for the place it goes to, so an area's steward moves hardware only within their
 * own area. At most eight pieces are located at one place. A retired piece takes no move.
 */
final readonly class SetHardwareLocation
{
    /**
     * @param  HardwareService  $hardware  Moves the piece.
     * @param  HardwarePlaces  $places  The place it goes to.
     * @param  HardwareResources  $resources  The piece's answer.
     */
    public function __construct(
        private HardwareService $hardware,
        private HardwarePlaces $places,
        private HardwareResources $resources,
    ) {}

    /**
     * Move it.
     *
     * @param  SetHardwareLocationRequest  $request  The type of place and its id.
     * @param  HardwareRecord  $hardwareId  The piece the path named.
     * @return Hardware|Refusal A refusal with code `invalidArgument` for a type of place its type does not
     *                          allow, `unknownReference` for a place not found, `locationFull` for a place
     *                          with eight pieces already, or `notFound` for a piece that is retired.
     */
    public function __invoke(SetHardwareLocationRequest $request, HardwareRecord $hardwareId): Hardware|Refusal
    {
        $caller = Caller::of($request);
        $target = $this->places->target($caller, $hardwareId->typeOf(), $request->type(), $request->id(), '');
        if ($target instanceof Refusal) {
            return $target;
        }
        $moved = $this->hardware->setLocation($hardwareId, $target);

        return $moved instanceof Refusal ? $moved : $this->resources->one($moved, $caller);
    }
}
