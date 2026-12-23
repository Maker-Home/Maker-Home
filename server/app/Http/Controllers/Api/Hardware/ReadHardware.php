<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hardware;

use App\Http\Resources\Hardware\Hardware;
use App\Models\Hardware\Hardware as HardwareRecord;
use App\Services\Hardware\HardwareResources;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * Read a piece of hardware (HW-1, INT-14): where it stands, when it was last seen and what it shows.
 */
final readonly class ReadHardware
{
    /**
     * @param  HardwareResources  $resources  The piece's answer.
     */
    public function __construct(private HardwareResources $resources) {}

    /** The piece, as the caller may see it. */
    public function __invoke(Request $request, HardwareRecord $hardwareId): Hardware
    {
        return $this->resources->one($hardwareId, Caller::of($request));
    }
}
