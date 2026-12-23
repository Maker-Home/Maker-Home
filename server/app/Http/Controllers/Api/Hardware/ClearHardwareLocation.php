<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hardware;

use App\Http\Resources\Hardware\Hardware;
use App\Models\Hardware\Hardware as HardwareRecord;
use App\Services\Hardware\HardwarePlaces;
use App\Services\Hardware\HardwareResources;
use App\Services\Hardware\HardwareService;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Locate a piece of hardware nowhere (HW-5, SEC-59): its key then reaches no tool and no area, and the key
 * itself is not touched. It asks a recent reauthentication, and the permission both for the piece as it
 * stands and for the piece as it will stand, in no area, which is the permission for every record, so an
 * area's steward does not move hardware out of their area. A piece located nowhere is answered as it is. A
 * retired piece takes no move.
 */
final readonly class ClearHardwareLocation
{
    /**
     * @param  HardwareService  $hardware  Moves the piece.
     * @param  HardwarePlaces  $places  Whether the caller may leave it nowhere.
     * @param  HardwareResources  $resources  The piece's answer.
     */
    public function __construct(
        private HardwareService $hardware,
        private HardwarePlaces $places,
        private HardwareResources $resources,
    ) {}

    /**
     * @return Hardware|Refusal A refusal with code `permissionMissing` where the caller does not reach
     *                          the piece as it would stand, or `notFound` for a piece that is retired.
     */
    public function __invoke(Request $request, HardwareRecord $hardwareId): Hardware|Refusal
    {
        $caller = Caller::of($request);
        $may = $this->places->mayPlaceNowhere($caller);
        if ($may instanceof Refusal) {
            return $may;
        }
        $moved = $this->hardware->clearLocation($hardwareId);

        return $moved instanceof Refusal ? $moved : $this->resources->one($moved, $caller);
    }
}
