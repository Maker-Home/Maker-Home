<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hooks;

use App\Http\Resources\Hooks\IncomingWebhook;
use App\Services\IncomingWebhooks\IncomingWebhookReplays;
use App\Services\Integrations\ProviderRecords;
use App\Support\Api\StandardRefusals;
use App\Support\IncomingWebhooks\IncomingWebhookRow;
use App\Support\Refusal;

/**
 * Process a stored incoming webhook again (docs/design.md OPS-13, INT-9): it waits on the webhook queue
 * again and the job for its record is pushed, so a failed call that now succeeds lets the calls it held
 * go on. The answer is the call as it now is, without its body.
 */
final readonly class ReplayIncomingWebhook
{
    /**
     * @param  IncomingWebhookReplays  $replays  Puts it back on the queue.
     * @param  ProviderRecords  $records  The providers' ids.
     */
    public function __construct(
        private IncomingWebhookReplays $replays,
        private ProviderRecords $records,
    ) {}

    /**
     * Replay it.
     *
     * @param  IncomingWebhookRow  $incomingWebhookId  The call the path named.
     * @return IncomingWebhook|Refusal A refusal with code `notFound` when its provider's record is gone.
     */
    public function __invoke(IncomingWebhookRow $incomingWebhookId): IncomingWebhook|Refusal
    {
        $providerId = $this->records->publicIds()[$incomingWebhookId->providerRecordId] ?? null;
        if ($providerId === null) {
            return StandardRefusals::notFound();
        }

        return IncomingWebhook::of($this->replays->replay($incomingWebhookId), $providerId, false);
    }
}
