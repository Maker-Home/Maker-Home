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
 * Process a stored incoming webhook again (OPS-13, INT-9): it waits on the webhook queue again and the
 * job for its record is pushed, so a failed call that now succeeds lets the calls it held go on. The
 * answer is the call as it now is, without its body. A call of which nothing is kept is refused with
 * `callNotKept`; one whose plugin is off, which nothing would work, with `pluginSwitchedOff`; one whose
 * plugin's record is gone with `notFound`; and one whose plugin's state is being changed past the wait
 * with `unavailable`.
 */
final readonly class ReplayIncomingWebhook
{
    /** The service that puts a call back on the queue, and the plugins' ids. */
    public function __construct(
        private IncomingWebhookReplays $replays,
        private PluginRecords $records,
    ) {}

    /**
     * Replay it.
     *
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
