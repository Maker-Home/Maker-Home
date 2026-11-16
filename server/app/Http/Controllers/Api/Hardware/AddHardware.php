<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hardware;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Hardware\AddHardwareRequest;
use App\Http\Resources\Hardware\AddedHardware;
use App\Http\Resources\Hardware\HardwareSetUp;
use App\Services\Hardware\HardwareAnswers;
use App\Services\Hardware\HardwarePlaces;
use App\Services\Hardware\HardwareService;
use App\Services\Places\NamedPlaces;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Add a piece of hardware (docs/design.md D38, R586, SEC-59, HW-5): its name and its type, where it is
 * located and the area it is added for, each if wanted, with a set-up code, behind a reauthentication
 * each time. An admin presses Add on the Hardware page, or Add hardware here on a tool's or an area's
 * page. An area's steward adds hardware in their own area alone: a place or an area they may not reach is
 * answered as one that does not exist, and hardware with neither is a system admin's to add.
 *
 * The answer carries the code this once: the hardware hands it in, by a scan or typed on its set-up
 * page, within ten minutes, and is given its key then, which no person sees. A repeat with the same
 * idempotency key is answered with the first answer and adds nothing. Adding is for a person only, so
 * the permission function refuses it to a key.
 */
final readonly class AddHardware
{
    /**
     * @param  HardwareService  $hardware  Adds the piece.
     * @param  HardwarePlaces  $places  Where it is located.
     * @param  NamedPlaces  $areas  The area it is added for.
     * @param  HardwareAnswers  $answers  The piece's answer.
     */
    public function __construct(
        private HardwareService $hardware,
        private HardwarePlaces $places,
        private NamedPlaces $areas,
        private HardwareAnswers $answers,
    ) {}

    /**
     * Add it.
     *
     * @param  AddHardwareRequest  $request  Its name, its type, its location and its area.
     * @return AddedHardware|Refusal A refusal with code `malformed` for a type of place its type does not
     *                               allow, `unknownReference` for a place or an area not found,
     *                               `permissionMissing` for neither, from a caller who may add hardware
     *                               only in some areas, or `locationFull` for a place with eight pieces.
     *
     * @throws \LogicException When the caller is not a person, which the permission function refuses.
     */
    public function __invoke(AddHardwareRequest $request): AddedHardware|Refusal
    {
        $caller = Caller::of($request);
        if ($caller->personId === null) {
            throw new \LogicException('Only a person holds the permission to manage hardware, which the API layer has checked.');
        }
        $type = $request->locationType();
        $locationId = $request->locationId();
        $location = $type === null || $locationId === null ? null : $this->places->target($caller, $request->type(), $type, $locationId, 'location.');
        if ($location instanceof Refusal) {
            return $location;
        }
        $addedFor = $request->areaId() !== null || $location === null ? $this->areas->areaOrNone($caller, Permission::AccessHardwareManage, $request->areaId(), 'areaId') : null;
        if ($addedFor instanceof Refusal) {
            return $addedFor;
        }
        $added = $this->hardware->add($request->name(), $request->type(), $caller->personId, $location, $addedFor);
        if ($added instanceof Refusal) {
            return $added;
        }

        return new AddedHardware($this->answers->one($added->hardware, $caller), HardwareSetUp::of($added));
    }
}
