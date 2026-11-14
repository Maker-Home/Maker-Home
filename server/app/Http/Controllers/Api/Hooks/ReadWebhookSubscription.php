<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hooks;

use App\Http\Resources\Hooks\WebhookSubscription;
use App\Models\Hooks\WebhookSubscription as WebhookSubscriptionRecord;
use App\Services\Hooks\WebhookDeliveries;

/**
 * Read one outgoing webhook subscription (docs/design.md INT-8), without its signing secret.
 *
 * The signing secret is shown only when the subscription is made or its address is changed. A removed
 * subscription is not found, like one that never was; its deliveries stay in the delivery log.
 */
final readonly class ReadWebhookSubscription
{
    /**
     * @param  WebhookDeliveries  $deliveries  When it last had a delivery taken.
     */
    public function __construct(private WebhookDeliveries $deliveries) {}

    /**
     * Read it.
     *
     * @param  WebhookSubscriptionRecord  $webhookSubscriptionId  The subscription the path named, one that holds.
     */
    public function __invoke(WebhookSubscriptionRecord $webhookSubscriptionId): WebhookSubscription
    {
        return WebhookSubscription::of($webhookSubscriptionId, $this->deliveries->lastDeliveredAt([$webhookSubscriptionId->id])[$webhookSubscriptionId->id] ?? null);
    }
}
