<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hardware;

use App\Http\Requests\Hardware\SetHardwareScreenRequest;
use App\Http\Resources\Hardware\Hardware;
use App\Models\Hardware\Hardware as HardwareRecord;
use App\Services\Hardware\HardwareResources;
use App\Services\Hardware\HardwareService;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Set what a piece of hardware shows while it waits (docs/design.md R519, INT-14, D38): a layout's name
 * and its named lines, which replace what it showed. An admin presses Change what it shows on the
 * Hardware page. The hardware reads it with readCurrentIntegrationKey. A piece that is retired is not
 * changed: it is answered as not found.
 */
final readonly class SetHardwareScreen
{
    /**
     * @param  HardwareService  $hardware  Sets it.
     * @param  HardwareResources  $resources  The piece's answer.
     */
    public function __construct(
        private HardwareService $hardware,
        private HardwareResources $resources,
    ) {}

    /**
     * Set it.
     *
     * @param  SetHardwareScreenRequest  $request  The layout and its values.
     * @param  HardwareRecord  $hardwareId  The piece the path named.
     * @return Hardware|Refusal A refusal with code `notFound` for a piece that is retired.
     */
    public function __invoke(SetHardwareScreenRequest $request, HardwareRecord $hardwareId): Hardware|Refusal
    {
        $changed = $this->hardware->setScreen($hardwareId, $request->screen());

        return $changed instanceof Refusal ? $changed : $this->resources->one($changed, Caller::of($request));
    }
}
