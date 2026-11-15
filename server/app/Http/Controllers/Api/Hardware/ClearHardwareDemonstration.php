<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hardware;

use App\Http\Resources\Hardware\Hardware;
use App\Models\Hardware\Hardware as HardwareRecord;
use App\Services\Hardware\HardwareAnswers;
use App\Services\Hardware\HardwareService;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Take a piece of hardware out of a demonstration (docs/design.md R576, D240): it goes back to its work at
 * once. An admin presses End the demonstration on the Hardware page. A piece in none is answered as it
 * stands, so a second call is the same as one. A piece that is retired is answered as not found.
 */
final readonly class ClearHardwareDemonstration
{
    /**
     * @param  HardwareService  $hardware  Clears it.
     * @param  HardwareAnswers  $answers  The piece's answer.
     */
    public function __construct(
        private HardwareService $hardware,
        private HardwareAnswers $answers,
    ) {}

    /**
     * Clear it.
     *
     * @param  Request  $request  The call, which carries the caller.
     * @param  HardwareRecord  $hardwareId  The piece the path named.
     * @return Hardware|Refusal A refusal with code `notFound` for a piece that is retired.
     */
    public function __invoke(Request $request, HardwareRecord $hardwareId): Hardware|Refusal
    {
        $changed = $this->hardware->clearDemonstration($hardwareId);

        return $changed instanceof Refusal ? $changed : $this->answers->one($changed, Caller::of($request));
    }
}
