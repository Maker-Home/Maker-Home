<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hardware;

use App\Http\Requests\Hardware\AddHardwareRequest;
use App\Http\Resources\Hardware\AddedHardware;
use App\Http\Resources\Hardware\HardwareSetUp;
use App\Services\Hardware\HardwareAnswers;
use App\Services\Hardware\HardwarePlaces;
use App\Services\Hardware\HardwareService;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Add a piece of hardware (docs/design.md D38, R586, SEC-59, HW-5, ACC-24): its name and its type, where it
 * is located if wanted, and the types of credential it reads, its type's starting list where none are
 * chosen, with a set-up code, behind a recent reauthentication. The area it belongs to
 * follows from where it is located (P6). An admin presses Add on the Hardware page, or Add hardware here
 * on a tool's or an area's page. An area's steward adds hardware in their own area alone: a place they
 * may not reach is answered as one that does not exist, and hardware located nowhere is a system admin's
 * to add.
 *
 * The answer carries the code this once: the hardware hands it in, by a scan or typed on its set-up
 * page, within ten minutes, and is given its key then, which no person sees. A repeat with the same
 * idempotency key is answered with the first answer and adds nothing. An integration key given the
 * permission adds a piece too, and the piece records the key as who added it and started its set-up
 * (API-22). Until the migration that keeps the key has run, a key is refused as unavailable.
 */
final readonly class AddHardware
{
    /**
     * @param  HardwareService  $hardware  Adds the piece.
     * @param  HardwarePlaces  $places  Where it is located, and whether the caller may leave it nowhere.
     * @param  HardwareAnswers  $answers  The piece's answer.
     * @param  ActedByCaller  $actors  Who adds it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether a piece keeps the key yet.
     */
    public function __construct(
        private HardwareService $hardware,
        private HardwarePlaces $places,
        private HardwareAnswers $answers,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Add it.
     *
     * @param  AddHardwareRequest  $request  Its name, its type and its location.
     * @return AddedHardware|Refusal A refusal with code `malformed` for a type of place its type does not
     *                               allow, `unknownReference` for a place not found, `permissionMissing`
     *                               for none, from a caller who may add hardware only in some areas, or
     *                               `locationFull` for a place with eight pieces, or `unavailable` for a
     *                               key, or for types chosen, while the update that keeps it has not run.
     */
    public function __invoke(AddHardwareRequest $request): AddedHardware|Refusal
    {
        $caller = Caller::of($request);
        $by = $this->actors->of($caller);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'add hardware', ['hardware.added_by_integration_key_id', 'hardware.set_up_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $type = $request->locationType();
        $locationId = $request->locationId();
        $location = $type === null || $locationId === null ? $this->places->mayPlaceNowhere($caller) : $this->places->target($caller, $request->type(), $type, $locationId, 'location.');
        if ($location instanceof Refusal) {
            return $location;
        }
        $added = $this->hardware->add($request->name(), $request->type(), $by, $location === true ? null : $location, $request->credentialTypes());
        if ($added instanceof Refusal) {
            return $added;
        }

        return new AddedHardware($this->answers->one($added->hardware, $caller), HardwareSetUp::of($added));
    }
}
