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
 * Take a call from a plugin's outside system (INT-9, SEC-26, OPS-13): the one address it calls, which only
 * a plugin that receives calls, fits and is not off has. The plugin proves the call; the server stores it,
 * answers at once, and processes it from the webhook queue.
 *
 * The call is public: it carries no credential of this API, only the plugin's own proof, and the body's
 * shape belongs to the plugin, so the contract does not describe it. The answer is 200 with no body, but for a
 * proven call whose plugin declares that it answers so and gave a short text for its sender to read, such
 * as the answer to an address check, sent as plain text, or a short XML document where its sender reads
 * one, a few printable characters at most ({@see WebhookResponse::MAX_LENGTH}). A proven call is stored
 * whatever its address's count, since a sender's address is shared by all its customers; one that arrived
 * before under the sender's own id for it, a sender's retry or a call played again, is answered as taken
 * and is neither stored nor worked again. A call that cannot be proven is refused with `noCredential` and
 * counted as a refused credential is, a failure of the incoming notification class against the caller's
 * address; one from an address past the class's failure number in the minute is answered `overLimit` with
 * `Retry-After`, and no row is stored for it ({@see IncomingWebhookDoor}). A plugin with no address is
 * refused with `notFound`, and a call that cannot be told now with `unavailable`.
 */
final readonly class ReceiveIncomingWebhook
{
    /** The door that proves and stores the call, and the clock that says when it arrived. */
    public function __construct(
        private IncomingWebhookDoor $door,
        private ClockInterface $clock,
    ) {}

    /**
     * Take it.
     *
     * @return OpaqueResponse|RefusalResponse|Refusal An empty answer when it is stored; the plugin's answer when
     *                                                it gave one for a proven call; a refusal with code `notFound` for a
     *                                                plugin with no address, `noCredential` for a call that is not
     *                                                proven, `unavailable` when it cannot be told now; the answer
     *                                                `overLimit`, with `Retry-After`, for an address past the
     *                                                class's failure number in the minute.
     */
    public function __invoke(ReceiveIncomingWebhookRequest $request, InstalledPlugin $pluginId): OpaqueResponse|RefusalResponse|Refusal
    {
        $received = $this->door->receive($pluginId, $request->call($this->clock), AddressDetails::of($request)->callerAddress());

        return match (true) {
            $received === true => new OpaqueResponse(null),
            $received instanceof WebhookResponse => new OpaqueResponse($received),
            default => $received,
        };
    }
}
