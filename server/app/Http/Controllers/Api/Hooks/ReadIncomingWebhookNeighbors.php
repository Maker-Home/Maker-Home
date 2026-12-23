<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hooks;

use App\Http\Requests\Hooks\ReadIncomingWebhookNeighborsRequest;
use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Services\IncomingWebhooks\IncomingWebhookRows;
use App\Services\Integrations\PluginRecords;
use App\Support\Api\StandardRefusals;
use App\Support\IncomingWebhooks\IncomingWebhookRow;
use App\Support\Refusal;

/**
 * Read where an incoming webhook stands in the log of incoming webhooks (ADM-1, OPS-13, INT-9): the calls
 * before and after it under the log's own filters and order, the newest first, its place and the total.
 * The read asks the log's permission and its recent reauthentication, and nothing more; a call whose
 * plugin's record is gone is refused with `notFound`, as reading it is. A call the filters do not keep
 * keeps its place by its own order; a plugin id that names no plugin lists nothing. Each neighbor is named
 * by when it arrived; nothing of a call's body or its headers is answered. The log is worked out afresh and
 * nothing is kept.
 */
final readonly class ReadIncomingWebhookNeighbors
{
    /** How a neighbor's moment of arrival is written: as the API writes every moment, in UTC. */
    private const string MOMENT_FORMAT = 'Y-m-d\TH:i:s\Z';

    /** The log, and the plugins' ids. */
    public function __construct(
        private IncomingWebhookRows $rows,
        private PluginRecords $records,
    ) {}

    /**
     * The call's place.
     *
     * @return ListNeighbors|Refusal A refusal with code `notFound` when its plugin's record is gone.
     *
     * @throws \LogicException When a stored id or state is not one the log writes.
     */
    public function __invoke(ReadIncomingWebhookNeighborsRequest $request, IncomingWebhookRow $incomingWebhookId): ListNeighbors|Refusal
    {
        $ids = $this->records->publicIds();
        if (! isset($ids[$incomingWebhookId->pluginRecordId])) {
            return StandardRefusals::notFound();
        }
        $neighbors = $this->rows->neighbors($incomingWebhookId, $request->listedPlugins($ids), $request->state());

        return ListNeighbors::of($neighbors->map(static fn (IncomingWebhookRow $call): ListNeighbor => new ListNeighbor(
            $call->publicId,
            $call->receivedAt->setTimezone(new \DateTimeZone('UTC'))->format(self::MOMENT_FORMAT),
        )));
    }
}
