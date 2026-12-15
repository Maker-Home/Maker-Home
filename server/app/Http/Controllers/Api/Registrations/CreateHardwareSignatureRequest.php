<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\Registrations\CreateHardwareSignatureRequestRequest;
use App\Http\Resources\Registrations\SignatureRequest as SignatureRequestResource;
use App\Services\Hardware\HardwareService;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\Permissions\RecordPermissions;
use App\Services\Registrations\HardwareSignatureRequests;
use App\Services\Registrations\SignatureRequestResources;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Make a signature request at the entrance station from the badge or the session pass a person scans there
 * (docs/design.md HW-11, HW-12, HW-14, AGR-6, ACC-30): the person is asked to sign, whole and on its own
 * page, the first agreement the hardware's place requires that they are not current in, whether or not a
 * tablet is pointed at a session. The answer carries the code's secret, this once, and what the place still
 * asks.
 *
 * The key asks `events.signatureRequest.create`, which a check-in tablet's holds always and a wall display's
 * while its screen is Sign an agreement (HW-9): the route's permission step asks it, whatever the type. A
 * caller that is not a key tied to hardware, a person's token among them, and the key of a piece retired,
 * is answered as not found.
 */
final readonly class CreateHardwareSignatureRequest
{
    /**
     * @param  ActedByCaller  $actors  The key that calls.
     * @param  HardwareService  $hardware  The piece the key stands for.
     * @param  HardwareSignatureRequests  $requests  Makes the request from the scan.
     * @param  SignatureRequestResources  $resources  The answer.
     */
    public function __construct(
        private ActedByCaller $actors,
        private HardwareService $hardware,
        private HardwareSignatureRequests $requests,
        private SignatureRequestResources $resources,
    ) {}

    /**
     * Make it.
     *
     * @param  CreateHardwareSignatureRequestRequest  $request  The credential scanned.
     * @return SignatureRequestResource|Refusal A refusal: `notFound` for a caller that is not a key tied to
     *                                          hardware, or a retired piece's; `permissionMissing` for a
     *                                          key that no longer holds the permission; `credentialNotAccepted`
     *                                          with its reason; `alreadySigned` for a person with nothing
     *                                          left to sign there.
     */
    public function __invoke(CreateHardwareSignatureRequestRequest $request): SignatureRequestResource|Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        $tablet = $by?->key === null ? null : $this->hardware->ofKey($by->key);
        if ($by === null || $tablet === null || $tablet->retired_at !== null) {
            return StandardRefusals::notFound();
        }
        $made = $this->requests->make($tablet, $request->credential(), $by);
        if ($made instanceof Refusal && $made->code === RefusalCode::PermissionMissing && $made->permission === Permission::EventsSignatureRequestCreate) {
            // A key that no longer holds the permission since the permission step: refused at the records, and counted as that step counts it.
            return RecordPermissions::notPermitted($request, Permission::EventsSignatureRequestCreate);
        }

        return $made instanceof Refusal ? $made : $this->resources->one($made->request, $made->secret);
    }
}
