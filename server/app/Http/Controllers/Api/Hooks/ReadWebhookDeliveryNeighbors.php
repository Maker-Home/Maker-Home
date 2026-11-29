<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hooks;

use App\Http\Requests\Hooks\ReadWebhookDeliveryNeighborsRequest;
use App\Http\Resources\Hooks\WebhookDelivery;
use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Services\Hooks\WebhookDeliveries;
use App\Support\Hooks\WebhookDeliveryRecord;

/**
 * Read where a delivery stands in the delivery log of outgoing webhooks (docs/design.md ADM-1, INT-8, ADM-5):
 * the deliveries before and after it under the log's own filters and order, the newest first, its place and
 * the total, so that a delivery's page can step through the log it was opened from, whole or kept to one
 * subscription. The log shows every caller who may read it every delivery, so the read asks the log's
 * permission and its recent reauthentication, and nothing more. A delivery the filters no longer keep keeps
 * its place by its own order; a subscription's id that names none lists nothing. Each neighbor is named by
 * its hook, as the log's row gives it; nothing of what was sent is in the answer. The log is worked out
 * afresh and nothing is kept.
 */
final readonly class ReadWebhookDeliveryNeighbors
{
    /**
     * @param  WebhookDeliveries  $deliveries  The log.
     */
    public function __construct(private WebhookDeliveries $deliveries) {}

    /**
     * The delivery's place.
     *
     * @param  ReadWebhookDeliveryNeighborsRequest  $request  The log's filters.
     * @param  WebhookDeliveryRecord  $webhookDeliveryId  The delivery the path named.
     *
     * @throws \LogicException When a stored id is not a public id, which only a broken row can be.
     */
    public function __invoke(ReadWebhookDeliveryNeighborsRequest $request, WebhookDeliveryRecord $webhookDeliveryId): ListNeighbors
    {
        $neighbors = $this->deliveries->neighbors($webhookDeliveryId, $request->filter());

        return ListNeighbors::of($neighbors->map(static fn (WebhookDeliveryRecord $delivery): ListNeighbor => new ListNeighbor(WebhookDelivery::inList($delivery)->id, $delivery->hookName->value)));
    }
}
