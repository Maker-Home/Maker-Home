<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\IntegrationKeys;

use App\Http\Resources\IntegrationKeys\CurrentIntegrationKey;
use App\Services\Access\AccessCheck;
use App\Services\Hardware\HardwareAnswers;
use App\Services\Hardware\HardwareService;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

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
 * the one on now or next ({@see HardwareAnswers::own()}), a private class's included. A reader at a door
 * kept unlocked by itself for an event learns until when, which the one decider works out at this read
 * ({@see AccessCheck::stateRead()}), and the first such read in a span writes the access record's one entry
 * for it, in this read's transaction, so the answer and the entry agree (EVT-39). It names no person,
 * and nothing of the key's maker, its addresses or another key.
 */
final readonly class ReadCurrentIntegrationKey
{
    /**
     * @param  IntegrationKeyService  $keys  Finds the key, and what it holds now.
     * @param  HardwareService  $hardware  Finds the hardware it stands for.
     * @param  HardwareAnswers  $answers  The hardware's answer, as the key may be given it.
     * @param  AccessCheck  $check  Whether the hardware's door is kept unlocked now, and its entry in the access record.
     * @param  ClockInterface  $clock  The moment of the read.
     */
    public function __construct(
        private IntegrationKeyService $keys,
        private HardwareService $hardware,
        private HardwareAnswers $answers,
        private AccessCheck $check,
        private ClockInterface $clock,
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
        if ($hardware === null) {
            return CurrentIntegrationKey::of($key, $this->keys->standingOf($key), null);
        }
        $unlock = $this->check->stateRead($key, $hardware, \DateTimeImmutable::createFromInterface($this->clock->now()));

        return CurrentIntegrationKey::of($key, $this->keys->standingOf($key), $this->answers->own($hardware, Caller::of($request), $unlock));
    }
}
