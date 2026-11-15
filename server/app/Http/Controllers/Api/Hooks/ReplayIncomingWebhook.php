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
 * Process a stored incoming webhook again (docs/design.md OPS-13, INT-9): it waits on the webhook queue
 * again and the job for its record is pushed, so a failed call that now succeeds lets the calls it held
 * go on. A call whose plugin is switched off is not played again, since nothing would work it. The answer
 * is the call as it now is, without its body.
 */
final readonly class ReplayIncomingWebhook
{
    /**
     * @param  IncomingWebhookReplays  $replays  Puts it back on the queue.
     * @param  PluginRecords  $records  The plugins' ids.
     */
    public function __construct(
        private IncomingWebhookReplays $replays,
        private PluginRecords $records,
    ) {}

    /**
     * Replay it.
     *
     * @param  IncomingWebhookRow  $incomingWebhookId  The call the path named.
     * @return IncomingWebhook|Refusal A refusal with code `notFound` when its plugin's record is gone,
     *                                 `callNotKept` when nothing of the call is kept, `pluginSwitchedOff`
     *                                 when its plugin is off, `unavailable` while the plugin's state is
     *                                 being changed past the wait.
     */
    public function __invoke(IncomingWebhookRow $incomingWebhookId): IncomingWebhook|Refusal
    {
        $pluginId = $this->records->publicIds()[$incomingWebhookId->pluginRecordId] ?? null;
        if ($pluginId === null) {
            return StandardRefusals::notFound();
        }

        $waiting = $this->replays->replay($incomingWebhookId);

        return $waiting instanceof Refusal ? $waiting : IncomingWebhook::of($waiting, $pluginId, false, $this->replays->mayGiveUp($waiting));
    }
}
