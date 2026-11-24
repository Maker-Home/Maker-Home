<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hardware;

use App\Http\Requests\Hardware\StartHardwareDemonstrationRequest;
use App\Http\Resources\Hardware\Hardware;
use App\Models\Hardware\Hardware as HardwareRecord;
use App\Services\Hardware\HardwareAnswers;
use App\Services\Hardware\HardwareService;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Put a piece of hardware in a demonstration (docs/design.md R576, D240, SEC-59): a name it plays by
 * itself, and the moment it ends by itself, which replace any demonstration it was in. An admin presses
 * Start a demonstration on the Hardware page.
 *
 * While it lasts, every access check from its key is refused, so it takes a reader out of use: it asks a
 * reauthentication. It is offered for a type whose key asks the access check. The server keeps the name and
 * does not know what it stands for. The hardware reads it with readCurrentIntegrationKey. A piece that is
 * retired, or of a type that does not ask the access check, is answered as not found.
 */
final readonly class StartHardwareDemonstration
{
    /**
     * @param  HardwareService  $hardware  Sets it.
     * @param  HardwareAnswers  $answers  The piece's answer.
     */
    public function __construct(
        private HardwareService $hardware,
        private HardwareAnswers $answers,
    ) {}

    /**
     * Set it.
     *
     * @param  StartHardwareDemonstrationRequest  $request  Which demonstration, and its end.
     * @param  HardwareRecord  $hardwareId  The piece the path named.
     * @return Hardware|Refusal A refusal with code `notFound` for a piece that is retired.
     */
    public function __invoke(StartHardwareDemonstrationRequest $request, HardwareRecord $hardwareId): Hardware|Refusal
    {
        $changed = $this->hardware->setDemonstration($hardwareId, $request->name(), $request->endsAt());

        return $changed instanceof Refusal ? $changed : $this->answers->one($changed, Caller::of($request));
    }
}
