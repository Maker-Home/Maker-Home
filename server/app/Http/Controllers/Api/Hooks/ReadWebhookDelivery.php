<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hooks;

use App\Http\Resources\Hooks\WebhookDelivery;
use App\Support\Hooks\WebhookDeliveryRecord;

/**
 * Read one outgoing webhook delivery (docs/design.md INT-8), with what was sent, behind a recent fresh
 * proof, since a subscription that carries personal data sent it.
 *
 * A delivery is read whatever it stands at, one on a subscription since removed included. Deliveries are
 * kept for as long as a setting keeps them and are then removed with what they sent; one that sent
 * personal data stays recorded as an export in the audit trail.
 */
final readonly class ReadWebhookDelivery
{
    /**
     * Read it.
     *
     * @param  WebhookDeliveryRecord  $webhookDeliveryId  The delivery the path named.
     *
     * @throws \JsonException When the stored body is not JSON.
     */
    public function __invoke(WebhookDeliveryRecord $webhookDeliveryId): WebhookDelivery
    {
        return WebhookDelivery::of($webhookDeliveryId, true);
    }
}
