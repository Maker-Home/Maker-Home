<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hooks;

use App\Http\Requests\Hooks\ListIncomingWebhooksRequest;
use App\Http\Resources\Hooks\IncomingWebhook;
use App\Http\Resources\Hooks\IncomingWebhookList;
use App\Services\IncomingWebhooks\IncomingWebhookReplays;
use App\Services\IncomingWebhooks\IncomingWebhookRows;
use App\Services\IncomingWebhooks\IncomingWebhookWorker;
use App\Services\Integrations\PluginRecords;
use App\Support\Refusal;

/**
 * Read the log of incoming webhooks (docs/design.md INT-9, OPS-13, ADM-5): every call a plugin's
 * outside system made, the newest first, and where its processing stands, without the bodies. A plugin
 * id that names no plugin lists nothing. A call that is done with, refused or processed, is removed
 * once it is older than a setting keeps calls; one that waits or has failed stays. The page says how many
 * calls of the plugins it is filtered to wait for a sender that could not be asked in its tries, and
 * since when.
 */
final readonly class ListIncomingWebhooks
{
    /**
     * @param  IncomingWebhookRows  $rows  The webhook queue.
     * @param  PluginRecords  $records  The plugins' ids.
     * @param  IncomingWebhookReplays  $replays  Whether each call can be given up now.
     */
    public function __construct(
        private IncomingWebhookRows $rows,
        private PluginRecords $records,
        private IncomingWebhookReplays $replays,
    ) {}

    /**
     * One page of the log.
     *
     * @param  ListIncomingWebhooksRequest  $request  The filters and the page.
     * @return IncomingWebhookList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     *
     * @throws \LogicException When a call listed names a plugin with no record, which the list's query leaves out.
     */
    public function __invoke(ListIncomingWebhooksRequest $request): IncomingWebhookList|Refusal
    {
        $ids = $this->records->publicIds();
        $pluginRecordId = $request->pluginRecordId($ids);
        $page = $this->rows->page($request->listedPlugins($ids), $request->state(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }
        $items = [];
        foreach ($page->items as $row) {
            $pluginId = $ids[$row->pluginRecordId] ?? throw new \LogicException('A call is listed only for a plugin on record.');
            $items[] = IncomingWebhook::of($row, $pluginId, false, $this->replays->mayGiveUp($row));
        }

        [$waiting, $since] = $this->rows->waitForTheirSender($pluginRecordId, IncomingWebhookWorker::ASK_BACK_TRIES);

        return new IncomingWebhookList($items, $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore, $waiting, $since);
    }
}
