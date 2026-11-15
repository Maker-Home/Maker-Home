<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\IntegrationKeys;

use App\Http\Resources\IntegrationKeys\CurrentIntegrationKey;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * Read the state of the integration key the call came with (docs/design.md API-22, INT-14, D38): its
 * name, what it may do now, how often it is expected to call, when it ends and what it is told to show
 * while it waits, and the demonstration it is in.
 *
 * It takes nothing, and any working key may call it, a frontend's beside a person's token as much as a
 * key alone, so it is public and its own code refuses a call that brought no key. A thing that calls it
 * about once a minute learns before anyone uses it whether it may do its work, and is heard from as any
 * call with a key is. It names no person, and nothing of the key's maker, its addresses or another key.
 */
final readonly class ReadCurrentIntegrationKey
{
    /**
     * @param  IntegrationKeyService  $keys  Finds the key, and what it holds now.
     * @param  ClockInterface  $clock  The moment of the read, against which a demonstration lasts.
     */
    public function __construct(
        private IntegrationKeyService $keys,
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

        return CurrentIntegrationKey::of($key, $this->keys->standingOf($key), $this->clock->now());
    }
}
