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
 * Retire a piece of hardware that is gone (HW-6): its keys are revoked, and it is kept on record only, to
 * be read and never changed again. A piece already retired is answered as it stands.
 */
final readonly class RetireHardware
{
    /**
     * @param  HardwareService  $hardware  Retires the piece.
     * @param  HardwareResources  $resources  The piece's answer.
     */
    public function __construct(
        private HardwareService $hardware,
        private HardwareResources $resources,
    ) {}

    /**
     * @return Hardware|Refusal A refusal with code `notFound` for a piece gone meanwhile.
     */
    public function __invoke(Request $request, HardwareRecord $hardwareId): Hardware|Refusal
    {
        $retired = $this->hardware->retire($hardwareId);

        return $retired instanceof Refusal ? $retired : $this->resources->one($retired, Caller::of($request));
    }
}
