<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\IntegrationKeys;

use App\Http\Resources\IntegrationKeys\CurrentIntegrationKey;
use App\Services\Hardware\HardwareAnswers;
use App\Services\Hardware\HardwareService;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read the state of the integration key the call came with (docs/design.md API-22, INT-14, D38): its
 * name, what it may do now, its pace, which is how often it is expected to call, when it ends, and the
 * hardware it stands for, whole, with what that hardware is told to show while it waits and the
 * demonstration it is in.
 *
 * It takes nothing, and any working key may call it, a frontend's beside a person's token as much as a
 * key alone, so it is public and its own code refuses a call that brought no key. A thing that calls it
 * at its pace learns before anyone uses it whether it may do its work, and is seen as any call with a
 * key is: the call is stamped before it is answered, so hardware reading itself reads itself online. A
 * reader calls it to learn what to show and whether to play a demonstration. A check-in tablet that
 * reaches a class is also given, for that class alone, its meetings and when check-in opens and closes at
 * the one on now or next ({@see HardwareAnswers::own()}), a private class's included. It names no person,
 * and nothing of the key's maker, its addresses or another key.
 */
final readonly class ReadCurrentIntegrationKey
{
    /**
     * @param  IntegrationKeyService  $keys  Finds the key, and what it holds now.
     * @param  HardwareService  $hardware  Finds the hardware it stands for.
     * @param  HardwareAnswers  $answers  The hardware's answer, as the key may be given it.
     */
    public function __construct(
        private IntegrationKeyService $keys,
        private HardwareService $hardware,
        private HardwareAnswers $answers,
    ) {}

    /**
     * The key's state.
     *
     * @param  Request  $request  The call, which carries the caller.
     * @return CurrentIntegrationKey|Refusal A refusal with code `noCredential` for a call that brought no
     *                                       key, a person's token alone among them.
     */
    public function __invoke(Request $request): CurrentIntegrationKey|Refusal
    {
        $keyId = Caller::of($request)->integrationKeyId;
        $key = $keyId === null ? null : $this->keys->find($keyId->value);
        if ($key === null) {
            return StandardRefusals::noCredential();
        }

        $hardware = $this->hardware->ofKey($key);

        return CurrentIntegrationKey::of($key, $this->keys->standingOf($key), $hardware === null ? null : $this->answers->own($hardware, Caller::of($request)));
    }
}
