<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hardware;

use App\Http\Resources\Hardware\HardwareSetUp;
use App\Models\Hardware\Hardware;
use App\Services\Hardware\HardwareService;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Start setting a piece of hardware up (docs/design.md R586, SEC-59): a new set-up code, behind a
 * recent reauthentication. An admin presses Set up on the Hardware page, for a piece not set up yet or revoked.
 *
 * The answer carries the code this once. A code that was waiting stops working. A piece that holds a
 * working key, online or offline, is refused as already set up: it is revoked first to be set up again, so a key is replaced in two plain
 * steps. A piece that is retired is not set up: it is answered as not found. An integration key given the
 * permission starts a set-up too, and the piece records the key; the key the code brings is then made by
 * the key's maker (API-22). Until the migration that keeps the key has run, a key is refused as
 * unavailable.
 */
final readonly class StartHardwareSetUp
{
    /**
     * @param  HardwareService  $hardware  Makes the code.
     * @param  ActedByCaller  $actors  Who starts it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether a piece keeps the key yet.
     */
    public function __construct(
        private HardwareService $hardware,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Start it.
     *
     * @param  Request  $request  The call, which carries the caller and nothing else.
     * @param  Hardware  $hardwareId  The piece the path named.
     * @return HardwareSetUp|Refusal A refusal with code `notFound` for a piece that is retired, or
     *                               `alreadySetUp` for one that holds a working key, or `unavailable`
     *                               for a key while the update that keeps it has not run.
     */
    public function __invoke(Request $request, Hardware $hardwareId): HardwareSetUp|Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'set up hardware', ['hardware.set_up_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $started = $this->hardware->startSetUp($hardwareId, $by);

        return $started instanceof Refusal ? $started : HardwareSetUp::of($started);
    }
}
