<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hardware;

use App\Http\Requests\Hardware\ChangeHardwareRequest;
use App\Http\Resources\Hardware\Hardware;
use App\Models\Hardware\Hardware as HardwareRecord;
use App\Services\Hardware\HardwareResources;
use App\Services\Hardware\HardwareService;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Change a piece of hardware (HW-1): its name. Its key is left as it is. A piece that is retired is not
 * changed: it is answered as not found.
 */
final readonly class ChangeHardware
{
    /**
     * @param  HardwareService  $hardware  Changes the piece.
     * @param  HardwareResources  $resources  The piece's answer.
     */
    public function __construct(
        private HardwareService $hardware,
        private HardwareResources $resources,
    ) {}

    /**
     * @return Hardware|Refusal A refusal with code `notFound` for a piece that is retired.
     */
    public function __invoke(ChangeHardwareRequest $request, HardwareRecord $hardwareId): Hardware|Refusal
    {
        $changed = $this->hardware->change($hardwareId, $request->name());
        if ($changed instanceof Refusal) {
            return $changed;
        }

        return $this->resources->one($changed, Caller::of($request));
    }
}
