<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hooks;

use App\Contracts\Capabilities\WebhookResponse;
use App\Http\Requests\Hooks\ReceiveIncomingWebhookRequest;
use App\Services\IncomingWebhooks\IncomingWebhookDoor;
use App\Support\Api\AddressDetails;
use App\Support\Api\OpaqueResponse;
use App\Support\Api\RefusalResponse;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Psr\Clock\ClockInterface;

/**
 * Take a call from a plugin's outside system (docs/design.md INT-9, SEC-26, OPS-13, D164): the one
 * address it calls, which only a plugin that receives calls, fits and is not off has. The plugin
 * proves the call; the server stores it, answers at once, and processes it from the webhook queue. The
 * answer has no body, but for a proven call whose plugin declares that it answers so and gave a short
 * text for its sender to read, such as the answer to an address check, which is sent as plain text, or a
 * short XML document where its sender reads one, a few printable characters at most
 * ({@see WebhookResponse::MAX_LENGTH}). It is public: the call carries no
 * credential of this API, only the plugin's own proof.
 *
 * The door proves every call first, and stores a proven call whatever its address's count, since a
 * sender's address is shared by all its customers (R204). A call that cannot be proven is counted as a
 * refused credential is, a failure of the incoming notification class against the caller's address; one
 * from an address past the class's failure number in the minute is answered `overLimit` with
 * `Retry-After`, and no row is stored for it ({@see IncomingWebhookDoor}).
 *
 * A proven call that arrived before under the sender's own id for it, a sender's retry or a call played
 * again, is answered as taken and is neither stored nor worked again. The body's shape belongs to the
 * plugin, so the contract does not describe it.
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
     * @param  InstalledPlugin  $pluginId  The plugin the path named.
     * @return OpaqueResponse|RefusalResponse|Refusal|null Null when it is stored; the plugin's answer when
     *                                                     it gave one for a proven call; a refusal with code `notFound` for a
     *                                                     plugin with no address, `noCredential` for a call that is not
     *                                                     proven, `unavailable` when it cannot be told now; the answer
     *                                                     `overLimit`, with `Retry-After`, for an address past the
     *                                                     class's failure number in the minute.
     */
    public function __invoke(ReceiveIncomingWebhookRequest $request, InstalledPlugin $pluginId): OpaqueResponse|RefusalResponse|Refusal|null
    {
        $received = $this->door->receive($pluginId, $request->call($this->clock), AddressDetails::of($request)->callerAddress());

        return match (true) {
            $received === true => null,
            $received instanceof WebhookResponse => new OpaqueResponse($received),
            default => $received,
        };
    }
}
