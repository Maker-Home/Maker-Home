<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hardware;

use App\Http\Resources\Hardware\Hardware;
use App\Models\Hardware\Hardware as HardwareRecord;
use App\Services\Hardware\HardwareResources;
use App\Services\Hardware\HardwareService;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Lock a piece of hardware an admin unlocked by hand (docs/design.md HW-16): its unlock ends now, and
 * nothing else does, so a session that holds its place unlocked still does, which the answer's
 * `unlockedFor` and `unlockedUntil` say. An admin presses Lock in More on the hardware's page. It asks no
 * reauthentication, since it can only shut. A piece with no unlock that holds is answered as it stands, so
 * a second call is the same as one. The piece is told at once by the hook `hardware.changed`. A piece that
 * is retired, or of a type that holds no latch, is answered as not found.
 */
final readonly class LockHardware
{
    /**
     * @param  HardwareService  $hardware  Ends the unlock.
     * @param  HardwareResources  $resources  The piece's answer.
     */
    public function __construct(
        private HardwareService $hardware,
        private HardwareResources $resources,
    ) {}

    /**
     * End it.
     *
     * @param  Request  $request  The call, which carries the caller.
     * @param  HardwareRecord  $hardwareId  The piece the path named.
     * @return Hardware|Refusal A refusal with code `notFound` for a piece that is retired or holds no latch.
     */
    public function __invoke(Request $request, HardwareRecord $hardwareId): Hardware|Refusal
    {
        $changed = $this->hardware->lock($hardwareId);

        return $changed instanceof Refusal ? $changed : $this->resources->one($changed, Caller::of($request));
    }
}
