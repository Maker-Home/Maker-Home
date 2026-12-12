<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hardware;

use App\Http\Requests\Hardware\SetHardwareSettingsRequest;
use App\Http\Resources\Hardware\Hardware;
use App\Models\Hardware\Hardware as HardwareRecord;
use App\Services\Hardware\HardwareResources;
use App\Services\Hardware\HardwareService;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Set a piece of hardware's settings (docs/design.md HW-17): the values its type states, sent whole, which
 * replace what it had. An admin saves the Settings section of the hardware's page. The piece reads them with
 * readCurrentIntegrationKey, and hears of a change by its hook. It asks the permission for the piece and no
 * reauthentication, as setting its screen does. A piece of a type that states no settings, and one that is
 * retired, are answered as not found. It is open to an integration key given the permission: the audit
 * trail records the key, as for every change to a piece.
 */
final readonly class SetHardwareSettings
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
     * @param  SetHardwareSettingsRequest  $request  The settings.
     * @param  HardwareRecord  $hardwareId  The piece the path named.
     * @return Hardware|Refusal A refusal with code `notFound` for a piece that is retired, or of a type that
     *                          states no settings.
     */
    public function __invoke(SetHardwareSettingsRequest $request, HardwareRecord $hardwareId): Hardware|Refusal
    {
        $changed = $this->hardware->setSettings($hardwareId, $request->settings());

        return $changed instanceof Refusal ? $changed : $this->resources->one($changed, Caller::of($request));
    }
}
