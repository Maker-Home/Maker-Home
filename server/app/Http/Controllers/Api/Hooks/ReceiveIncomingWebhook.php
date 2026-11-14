<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hooks;

use App\Contracts\Capabilities\CallAnswer;
use App\Http\Requests\Hooks\ReceiveIncomingWebhookRequest;
use App\Services\IncomingWebhooks\IncomingWebhookDoor;
use App\Support\Api\AddressFacts;
use App\Support\Api\OpaqueAnswer;
use App\Support\Api\RefusalResponse;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;
use Psr\Clock\ClockInterface;

/**
 * Take a call from a provider's outside system (docs/design.md INT-9, SEC-26, OPS-13, D164): the one
 * address it calls, which only a provider that receives calls, fits and is not off has. The provider
 * proves the call; the server stores it, answers at once, and processes it from the webhook queue. The
 * answer has no body, but for a proven call whose provider declares that it answers so and gave a short
 * text for its sender to read, such as the answer to an address check, which is sent as plain text, a few
 * printable characters at most ({@see CallAnswer::MAX_LENGTH}). It is public: the call carries no
 * credential of this API, only the provider's own proof.
 *
 * The door proves every call first, and stores a proven call whatever its address's count, since a
 * sender's address is shared by all its customers (R204). A call that cannot be proven is counted as a
 * refused credential is, against the caller's address; one from an address past the number a minute is
 * answered `overLimit` with `Retry-After`, and no row is stored for it ({@see IncomingWebhookDoor}).
 *
 * A proven call that arrived before under the sender's own id for it, a sender's retry or a call played
 * again, is answered as taken and is neither stored nor worked again. The body's shape belongs to the
 * provider, so the contract does not describe it.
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
     * @return OpaqueAnswer|RefusalResponse|Refusal|null Null when it is stored; the provider's answer when
     *                                                   it gave one for a proven call; a refusal with code `notFound` for a
     *                                                   provider with no address, `noCredential` for a call that is not
     *                                                   proven, `unavailable` when it cannot be told now; the answer
     *                                                   `overLimit`, with `Retry-After`, for an address past the number
     *                                                   of unproven calls a minute.
     */
    public function __invoke(ReceiveIncomingWebhookRequest $request, InstalledProvider $providerId): OpaqueAnswer|RefusalResponse|Refusal|null
    {
        $received = $this->door->receive($providerId, $request->call($this->clock), AddressFacts::of($request)->callerAddress());

        return match (true) {
            $received === true => null,
            $received instanceof CallAnswer => new OpaqueAnswer($received),
            default => $received,
        };
    }
}
