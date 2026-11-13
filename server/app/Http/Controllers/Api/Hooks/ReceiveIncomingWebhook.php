<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hooks;

use App\Contracts\RateLimits\RefusedCredentialLimit;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\Hooks\ReceiveIncomingWebhookRequest;
use App\Services\IncomingWebhooks\IncomingWebhookDoor;
use App\Services\Integrations\RollbackProofWrites;
use App\Support\Api\RefusalResponse;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;
use Psr\Clock\ClockInterface;

/**
 * Take a call from a provider's outside system (docs/design.md INT-9, SEC-26, OPS-13, D164): the one
 * address it calls, which only a provider that receives calls, fits and is not off has. The provider
 * proves the call; the server stores it, answers at once with no body, and processes it from the webhook
 * queue. It is public: the call carries no credential of this API, only the provider's own proof.
 *
 * A call that cannot be proven is counted as a refused credential is ({@see RefusedCredentialLimit}): a
 * security event against the caller's address, and past the number a minute the answer is `overLimit`
 * with `Retry-After`. The count is kept through the rollback the refusal makes, as the refused call is.
 */
final readonly class ReceiveIncomingWebhook
{
    /**
     * @param  IncomingWebhookDoor  $door  Proves and stores the call.
     * @param  ClockInterface  $clock  When it arrived.
     * @param  RefusedCredentialLimit  $refusedCredentials  Counts an unproven call against the caller's address.
     * @param  RollbackProofWrites  $outlasting  Keeps the count through the refusal's rollback.
     */
    public function __construct(
        private IncomingWebhookDoor $door,
        private ClockInterface $clock,
        private RefusedCredentialLimit $refusedCredentials,
        private RollbackProofWrites $outlasting,
    ) {}

    /**
     * Take it.
     *
     * @param  ReceiveIncomingWebhookRequest  $request  The call.
     * @param  InstalledProvider  $providerId  The provider the path named.
     * @return RefusalResponse|Refusal|null Null when it is stored; a refusal with code `notFound` for a
     *                                      provider with no address, `noCredential` for a call that is not
     *                                      proven, `unavailable` when it cannot be told now; the answer
     *                                      `overLimit`, with `Retry-After`, for an address past the number
     *                                      of unproven calls a minute.
     */
    public function __invoke(ReceiveIncomingWebhookRequest $request, InstalledProvider $providerId): RefusalResponse|Refusal|null
    {
        $received = $this->door->receive($providerId, $request->call($this->clock));
        if (! $received instanceof Refusal) {
            return null;
        }
        if ($received->code !== RefusalCode::NoCredential) {
            return $received;
        }
        $overLimit = null;
        $this->outlasting->write(function () use ($request, &$overLimit): void {
            $overLimit = $this->refusedCredentials->refusedCredential($request);
        });

        return $overLimit ?? $received;
    }
}
