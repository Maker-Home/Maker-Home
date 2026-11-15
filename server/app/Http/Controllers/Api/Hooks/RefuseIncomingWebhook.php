<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hooks;

use App\Http\Resources\Hooks\IncomingWebhook;
use App\Services\IncomingWebhooks\IncomingWebhookReplays;
use App\Services\Integrations\PluginRecords;
use App\Support\Api\StandardRefusals;
use App\Support\IncomingWebhooks\IncomingWebhookRow;
use App\Support\Refusal;

/**
 * Give up a stored incoming webhook that failed, one that waits for a plugin that is off or does not
 * fit, which nothing would work, or one that waits, unproven, for a sender that could not be asked in
 * its tries (docs/design.md OPS-13, INT-15, R213, R354): it is marked refused, so it holds the later
 * calls about its record no more and they go on, and a plugin whose failed calls will never succeed can
 * be switched off. Its last error names who gave it up, and it is kept for the days of the setting from
 * the moment it was given up. A proven call keeps what was kept of it, so it can still be replayed; what
 * was kept of a call never proven, or of one whose kept body cannot be read, is cleared. The answer is
 * the call as it now is, without its body.
 */
final readonly class RefuseIncomingWebhook
{
    /**
     * @param  IncomingWebhookReplays  $replays  Gives it up.
     * @param  PluginRecords  $records  The plugins' ids.
     */
    public function __construct(
        private IncomingWebhookReplays $replays,
        private PluginRecords $records,
    ) {}

    /**
     * Give it up.
     *
     * @param  IncomingWebhookRow  $incomingWebhookId  The call the path named.
     * @return IncomingWebhook|Refusal A refusal with code `notFailed` for a call that cannot be given
     *                                 up now, or `notFound` when its plugin's record is gone.
     */
    public function __invoke(IncomingWebhookRow $incomingWebhookId): IncomingWebhook|Refusal
    {
        $pluginId = $this->records->publicIds()[$incomingWebhookId->pluginRecordId] ?? null;
        if ($pluginId === null) {
            return StandardRefusals::notFound();
        }
        $given = $this->replays->giveUp($incomingWebhookId);

        return $given instanceof Refusal ? $given : IncomingWebhook::of($given, $pluginId, false, $this->replays->mayGiveUp($given));
    }
}
