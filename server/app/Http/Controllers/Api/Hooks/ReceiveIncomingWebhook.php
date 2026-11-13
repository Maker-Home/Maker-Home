<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hooks;

use App\Http\Requests\Hooks\ReceiveIncomingWebhookRequest;
use App\Services\IncomingWebhooks\IncomingWebhookDoor;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;
use Psr\Clock\ClockInterface;

/**
 * Take a call from a provider's outside system (docs/design.md INT-9, SEC-26, OPS-13, D164): the one
 * address it calls, which only a provider that receives calls, fits and is not off has. The provider
 * proves the call; the server stores it, answers at once with no body, and processes it from the webhook
 * queue. It is public: the call carries no credential of this API, only the provider's own proof.
 */
final readonly class ReceiveIncomingWebhook
{
    /**
     * @param  IncomingWebhookDoor  $door  Proves and stores the call.
     * @param  ClockInterface  $clock  When it arrived.
     */
    public function __construct(
        private IncomingWebhookDoor $door,
        private ClockInterface $clock,
    ) {}

    /**
     * Take it.
     *
     * @param  ReceiveIncomingWebhookRequest  $request  The call.
     * @param  InstalledProvider  $providerId  The provider the path named.
     * @return ?Refusal Null when it is stored; a refusal with code `notFound` for a provider with no address,
     *                  `noCredential` for a call that is not proven, `unavailable` when it cannot be told now.
     */
    public function __invoke(ReceiveIncomingWebhookRequest $request, InstalledProvider $providerId): ?Refusal
    {
        $received = $this->door->receive($providerId, $request->call($this->clock));

        return $received instanceof Refusal ? $received : null;
    }
}
