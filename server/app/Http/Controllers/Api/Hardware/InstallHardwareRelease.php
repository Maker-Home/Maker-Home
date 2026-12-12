<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hardware;

use App\Http\Requests\Hardware\InstallHardwareReleaseRequest;
use App\Http\Resources\Hardware\Hardware;
use App\Models\Hardware\Hardware as HardwareRecord;
use App\Services\Hardware\HardwareResources;
use App\Services\HardwareReleases\HardwareReleaseOrders;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Order a piece of hardware to run a release (docs/design.md HW-15, SEC-59): a release of its own type, a
 * later one or an earlier one, which is going back, in place of any order it had. An admin who manages the
 * piece presses Update on its row of the Hardware page, with a recent reauthentication; Update all sends one
 * for each piece it orders.
 *
 * The order stands for 24 hours, or until the piece states that version, and the piece learns it in its own
 * state read (`release`). It records who made it, a person or an integration key alike, when, and the
 * version it goes back from: the version the piece last stated, where that is higher than the release's.
 * The form sends the version it showed, and where the piece now states another, the order is refused as
 * changed since it was read, and is made again. Each order is written to the audit trail with the version
 * it goes back from. A retired piece is answered as not found.
 */
final readonly class InstallHardwareRelease
{
    /**
     * @param  HardwareReleaseOrders  $orders  Makes the order.
     * @param  HardwareResources  $resources  The piece's answer.
     * @param  ActedByCaller  $actors  Who orders it: the caller's person, or an integration key.
     */
    public function __construct(
        private HardwareReleaseOrders $orders,
        private HardwareResources $resources,
        private ActedByCaller $actors,
    ) {}

    /**
     * Order it.
     *
     * @param  InstallHardwareReleaseRequest  $request  The release, and the version the form showed.
     * @param  HardwareRecord  $hardwareId  The piece the path named.
     * @return Hardware|Refusal A refusal with code `notFound` for a piece that is retired, `unknownReference`
     *                          for a release not on file or of another type, or `changedSinceRead` where the
     *                          piece now states another version than the form showed.
     */
    public function __invoke(InstallHardwareReleaseRequest $request, HardwareRecord $hardwareId): Hardware|Refusal
    {
        $caller = Caller::of($request);
        $by = $this->actors->of($caller);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $ordered = $this->orders->order($hardwareId, $request->releaseId(), $request->softwareVersion(), $by);

        return $ordered instanceof Refusal ? $ordered : $this->resources->one($ordered, $caller);
    }
}
