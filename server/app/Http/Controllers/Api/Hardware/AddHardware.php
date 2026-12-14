<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hardware;

use App\Http\Requests\Hardware\AddHardwareRequest;
use App\Http\Resources\Hardware\Hardware;
use App\Services\Hardware\HardwarePlaces;
use App\Services\Hardware\HardwareResources;
use App\Services\Hardware\HardwareService;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Add a piece of hardware (docs/design.md D38, R586, SEC-59, HW-5, ACC-24): its name and its type, where it
 * is located if wanted, and the types of credential it reads, its type's starting list where none are
 * chosen, behind a recent reauthentication. The area it belongs to
 * follows from where it is located (P6). An admin presses New hardware on the Hardware page, or New hardware here
 * on a tool's or an area's page. An area's steward adds hardware in their own area alone: a place they
 * may not reach is answered as one that does not exist, and hardware located nowhere is a system admin's
 * to add.
 *
 * The answer is the piece, as its read gives it, not set up yet: it is set up by making an integration key
 * tied to it (HW-4). A repeat with the same idempotency key is answered with the first answer and adds
 * nothing. An integration key given the permission adds a piece too, and the piece records the key as
 * who added it (API-22). Until the migration that keeps the key has run, a key is refused as unavailable.
 */
final readonly class AddHardware
{
    /**
     * @param  HardwareService  $hardware  Adds the piece.
     * @param  HardwarePlaces  $places  Where it is located, and whether the caller may leave it nowhere.
     * @param  HardwareResources  $resources  The piece's answer.
     * @param  ActedByCaller  $actors  Who adds it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether a piece keeps the key yet.
     */
    public function __construct(
        private HardwareService $hardware,
        private HardwarePlaces $places,
        private HardwareResources $resources,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Add it.
     *
     * @param  AddHardwareRequest  $request  Its name, its type and its location.
     * @return Hardware|Refusal A refusal with code `invalidArgument` for a type of place its type does not
     *                          allow, `unknownReference` for a place not found, `permissionMissing` for
     *                          none, from a caller who may add hardware only in some areas, or
     *                          `locationFull` for a place with eight pieces, or `unavailable` for a key,
     *                          or for types chosen, while the update that keeps it has not run.
     */
    public function __invoke(AddHardwareRequest $request): Hardware|Refusal
    {
        $caller = Caller::of($request);
        $by = $this->actors->of($caller);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'add hardware', ['hardware.added_by_integration_key_id']);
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

        return $this->resources->one($added, $caller);
    }
}
