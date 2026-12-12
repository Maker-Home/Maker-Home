<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hardware;

use App\Http\Requests\Hardware\UnlockHardwareRequest;
use App\Http\Resources\Hardware\Hardware;
use App\Models\Hardware\Hardware as HardwareRecord;
use App\Services\Hardware\HardwareResources;
use App\Services\Hardware\HardwareService;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Unlock a piece of hardware by hand for a set time (docs/design.md HW-16, SEC-59): the door it is located
 * at stays open, or the tool stays switched on, for anyone until then, and nobody who uses it is recorded.
 * An admin presses Unlock on the admin home or in More on the hardware's page. A second unlock replaces the
 * first. It asks a reauthentication, since it opens a door with nobody asked.
 *
 * The unlock is kept on the hardware's record with who made it, a person or a key, audited, and the piece is
 * told at once by the hook `hardware.changed` and reads its state. A piece that cannot be unlocked now is
 * refused as `cannotUnlock`, with the words of its cause, which the hardware's `cannotUnlockReason` gives
 * too. A piece that is retired, or of a type that holds no latch, is answered as not found.
 */
final readonly class UnlockHardware
{
    /**
     * @param  HardwareService  $hardware  Unlocks it.
     * @param  HardwareResources  $resources  The piece's answer.
     * @param  ActedByCaller  $actors  Who unlocks it: the caller's person, or an integration key.
     */
    public function __construct(
        private HardwareService $hardware,
        private HardwareResources $resources,
        private ActedByCaller $actors,
    ) {}

    /**
     * Unlock it.
     *
     * @param  UnlockHardwareRequest  $request  For how long.
     * @param  HardwareRecord  $hardwareId  The piece the path named.
     * @return Hardware|Refusal A refusal with code `notFound` for a piece that is retired or holds no
     *                          latch, `cannotUnlock`, or `noCredential` for a call that brought none.
     */
    public function __invoke(UnlockHardwareRequest $request, HardwareRecord $hardwareId): Hardware|Refusal
    {
        $caller = Caller::of($request);
        $by = $this->actors->of($caller);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $changed = $this->hardware->unlock($hardwareId, $request->seconds(), $by);

        return $changed instanceof Refusal ? $changed : $this->resources->one($changed, $caller);
    }
}
