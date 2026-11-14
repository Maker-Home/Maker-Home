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
 * Give up a stored incoming webhook that failed, or one that waits for a provider that is off or does not
 * fit, which nothing would work (docs/design.md OPS-13, INT-15, R213): it is marked refused, so it holds
 * the later calls about its record no more and they go on, and a provider whose failed calls will never
 * succeed can be switched off. It keeps its body, its last error names who gave it up, and it is kept for
 * the days of the setting from the moment it was given up, so a proven call given up can still be
 * replayed. The answer is the call as it now is, without its body.
 */
final readonly class RefuseIncomingWebhook
{
    /**
     * @param  IncomingWebhookReplays  $replays  Gives it up.
     * @param  ProviderRecords  $records  The providers' ids.
     */
    public function __construct(
        private IncomingWebhookReplays $replays,
        private ProviderRecords $records,
    ) {}

    /**
     * Give it up.
     *
     * @param  IncomingWebhookRow  $incomingWebhookId  The call the path named.
     * @return IncomingWebhook|Refusal A refusal with code `notFailed` for a call that has not failed and
     *                                 is not left waiting by its provider, or `notFound` when its
     *                                 provider's record is gone.
     */
    public function __invoke(IncomingWebhookRow $incomingWebhookId): IncomingWebhook|Refusal
    {
        $providerId = $this->records->publicIds()[$incomingWebhookId->providerRecordId] ?? null;
        if ($providerId === null) {
            return StandardRefusals::notFound();
        }
        $given = $this->replays->giveUp($incomingWebhookId);

        return $given instanceof Refusal ? $given : IncomingWebhook::of($given, $providerId, false);
    }
}
