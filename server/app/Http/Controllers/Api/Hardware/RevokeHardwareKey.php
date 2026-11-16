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
 * Revoke a piece of hardware's key (docs/design.md R586, API-22, SEC-29): it stops working at once. The
 * record stays, and setting it up again brings it back. An admin presses Revoke on the Hardware page. A piece with no key that works is answered as it stands, so a second call is the
 * same as one.
 */
final readonly class RevokeHardwareKey
{
    /**
     * @param  HardwareService  $hardware  Revokes the key.
     * @param  HardwareAnswers  $answers  The piece's answer.
     */
    public function __construct(
        private HardwareService $hardware,
        private HardwareAnswers $answers,
    ) {}

    /**
     * Revoke it.
     *
     * @param  Request  $request  The call, which carries the caller.
     * @param  HardwareRecord  $hardwareId  The piece the path named.
     * @return Hardware|Refusal A refusal with code `notFound` for a piece gone meanwhile.
     */
    public function __invoke(Request $request, HardwareRecord $hardwareId): Hardware|Refusal
    {
        $revoked = $this->hardware->revokeKey($hardwareId);

        return $revoked instanceof Refusal ? $revoked : $this->answers->one($revoked, Caller::of($request));
    }
}
