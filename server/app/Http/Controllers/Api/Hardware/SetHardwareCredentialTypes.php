<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hardware;

use App\Http\Requests\Hardware\SetHardwareCredentialTypesRequest;
use App\Http\Resources\Hardware\Hardware;
use App\Models\Hardware\Hardware as HardwareRecord;
use App\Services\Hardware\HardwareResources;
use App\Services\Hardware\HardwareService;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Set the types of credential a piece of hardware reads (docs/design.md ACC-24, SEC-59): what it reads is a
 * fact on its own record, and a credential of a type it does not read is answered at it as a code that
 * belongs to nobody. A reader whose maker fitted a card reader is set to read access cards here, and no
 * other reader reads a card's number. An admin sets it on the Hardware page.
 *
 * It asks a recent reauthentication, since it changes what opens a door, and the permission for the piece,
 * so an area's steward sets it only for hardware in their own area. The same types in another order change
 * nothing and write nothing. A retired piece is answered as not found. It is open to an integration key
 * given the permission: the audit trail records the key, as for every change to a piece.
 */
final readonly class SetHardwareCredentialTypes
{
    /**
     * @param  HardwareService  $hardware  Sets them.
     * @param  HardwareResources  $resources  The piece's answer.
     */
    public function __construct(
        private HardwareService $hardware,
        private HardwareResources $resources,
    ) {}

    /**
     * Set them.
     *
     * @param  SetHardwareCredentialTypesRequest  $request  The types.
     * @param  HardwareRecord  $hardwareId  The piece the path named.
     * @return Hardware|Refusal A refusal with code `notFound` for a piece that is retired, or `unavailable`
     *                          while the update that keeps the types has not run.
     */
    public function __invoke(SetHardwareCredentialTypesRequest $request, HardwareRecord $hardwareId): Hardware|Refusal
    {
        $changed = $this->hardware->setCredentialTypes($hardwareId, $request->credentialTypes());

        return $changed instanceof Refusal ? $changed : $this->resources->one($changed, Caller::of($request));
    }
}
