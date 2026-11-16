<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hardware;

use App\Http\Resources\Hardware\Hardware;
use App\Models\Hardware\Hardware as HardwareRecord;
use App\Services\Hardware\HardwareAnswers;
use App\Services\Hardware\HardwarePlaces;
use App\Services\Hardware\HardwareService;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Locate a piece of hardware nowhere (docs/design.md HW-5, SEC-59): its key then reaches no tool and no
 * area, and the key itself is not touched. An admin presses Move on the Hardware page and chooses
 * nowhere. It asks a recent reauthentication, and the permission both for the piece as it stands and for the piece
 * as it will stand, under the area it was added for, so an area's steward does not move hardware out of
 * their area. A piece located nowhere is answered as it is. A retired piece takes no move.
 */
final readonly class ClearHardwareLocation
{
    /**
     * @param  HardwareService  $hardware  Moves the piece.
     * @param  HardwarePlaces  $places  Whether the caller may leave it nowhere.
     * @param  HardwareAnswers  $answers  The piece's answer.
     */
    public function __construct(
        private HardwareService $hardware,
        private HardwarePlaces $places,
        private HardwareAnswers $answers,
    ) {}

    /**
     * Clear it.
     *
     * @param  Request  $request  The call, which carries the caller.
     * @param  HardwareRecord  $hardwareId  The piece the path named.
     * @return Hardware|Refusal A refusal with code `permissionMissing` or `notFound` where the caller does
     *                          not reach the piece as it would stand, or `notFound` for a piece that is
     *                          retired.
     */
    public function __invoke(Request $request, HardwareRecord $hardwareId): Hardware|Refusal
    {
        $caller = Caller::of($request);
        $may = $this->places->mayLeaveNowhere($caller, $hardwareId);
        if ($may instanceof Refusal) {
            return $may;
        }
        $moved = $this->hardware->clearLocation($hardwareId);

        return $moved instanceof Refusal ? $moved : $this->answers->one($moved, $caller);
    }
}
