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
 * Retire a piece of hardware that is gone (docs/design.md D38, R586): its key is revoked, a waiting
 * set-up code stops working, and it is kept on record only, to be read and never changed again. An admin
 * presses Retire on the Hardware page. A piece already retired is answered as it stands.
 */
final readonly class RetireHardware
{
    /**
     * @param  HardwareService  $hardware  Retires the piece.
     * @param  HardwareAnswers  $answers  The piece's answer.
     */
    public function __construct(
        private HardwareService $hardware,
        private HardwareAnswers $answers,
    ) {}

    /**
     * Retire it.
     *
     * @param  Request  $request  The call, which carries the caller.
     * @param  HardwareRecord  $hardwareId  The piece the path named.
     * @return Hardware|Refusal A refusal with code `notFound` for a piece gone meanwhile.
     */
    public function __invoke(Request $request, HardwareRecord $hardwareId): Hardware|Refusal
    {
        $retired = $this->hardware->retire($hardwareId);

        return $retired instanceof Refusal ? $retired : $this->answers->one($retired, Caller::of($request));
    }
}
