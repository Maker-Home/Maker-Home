<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hardware;

use App\Http\Resources\Hardware\HardwareSetUp;
use App\Models\Hardware\Hardware;
use App\Services\Hardware\HardwareService;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Start setting a piece of hardware up (docs/design.md R586, SEC-59): a new set-up code, behind a
 * reauthentication each time. An admin presses Set up on the Hardware page, for a piece not set up yet or revoked.
 *
 * The answer carries the code this once. A code that was waiting stops working. A piece that holds a
 * working key, online or offline, is refused as already set up: it is revoked first to be set up again, so a key is replaced in two plain
 * steps. A piece that is retired is not set up: it is answered as not found. Setting up is for a person only, so the permission function refuses it to
 * a key.
 */
final readonly class StartHardwareSetUp
{
    /**
     * @param  HardwareService  $hardware  Makes the code.
     */
    public function __construct(private HardwareService $hardware) {}

    /**
     * Start it.
     *
     * @param  Request  $request  The call, which carries the caller and nothing else.
     * @param  Hardware  $hardwareId  The piece the path named.
     * @return HardwareSetUp|Refusal A refusal with code `notFound` for a piece that is retired, or
     *                               `alreadySetUp` for one that holds a working key.
     *
     * @throws \LogicException When the caller is not a person, which the permission function refuses.
     */
    public function __invoke(Request $request, Hardware $hardwareId): HardwareSetUp|Refusal
    {
        $caller = Caller::of($request);
        if ($caller->personId === null) {
            throw new \LogicException('Only a person holds the permission to manage hardware, which the API layer has checked.');
        }
        $started = $this->hardware->startSetUp($hardwareId, $caller->personId);

        return $started instanceof Refusal ? $started : HardwareSetUp::of($started);
    }
}
