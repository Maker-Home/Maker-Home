<?php

declare(strict_types=1);

namespace Tests\Support\FirstParty\FrontendSignIn;

use App\Contracts\ActorContext;
use App\Support\FirstParty\FirstPartyCall;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Request;

/**
 * What a sample first-party operation saw of its call: the actor the layer set, the transactions open,
 * and what the first-party step kept on the request.
 */
final readonly class PassedCalls
{
    /**
     * @param  ActorContext  $actors  The actor set.
     * @param  ConnectionInterface  $database  The transactions open.
     */
    public function __construct(
        private ActorContext $actors,
        private ConnectionInterface $database,
    ) {}

    /**
     * What the call was seen as.
     *
     * @param  Request  $request  The call.
     *
     * @throws \LogicException When the layer set no actor.
     */
    public function of(Request $request): PassedCall
    {
        $actor = $this->actors->current() ?? throw new \LogicException('The layer sets the actor before an operation runs.');
        $origin = $request->attributes->get(FirstPartyCall::ORIGIN_ATTRIBUTE);
        $pressedAs = $request->attributes->get(FirstPartyCall::PRESSED_AS_ATTRIBUTE);
        $device = $request->attributes->get(FirstPartyCall::DEVICE_ATTRIBUTE);

        return new PassedCall(
            $actor->type->value,
            $actor->credentialType->value,
            $actor->cause,
            $actor->integrationKeyId,
            $actor->vouchingIntegrationKeyId,
            $actor->statedAddress,
            $this->database->transactionLevel(),
            is_string($pressedAs) ? $pressedAs : null,
            is_string($device) ? $device : null,
            is_string($origin) ? $origin : '',
            $request->cookies->count() > 0,
        );
    }
}
