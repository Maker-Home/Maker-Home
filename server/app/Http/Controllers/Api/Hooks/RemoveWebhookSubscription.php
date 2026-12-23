<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hooks;

use App\Models\Hooks\WebhookSubscription;
use App\Services\Hooks\WebhookSubscriptions;

/**
 * Remove an outgoing webhook subscription (INT-8): nothing more is delivered to its address, a delivery
 * still waiting among them. Its delivery log stays.
 */
final readonly class RemoveWebhookSubscription
{
    /** The subscriptions. */
    public function __construct(private WebhookSubscriptions $subscriptions) {}

    /** Remove it, one that holds. */
    public function __invoke(WebhookSubscription $webhookSubscriptionId): null
    {
        $this->subscriptions->remove($webhookSubscriptionId);

        return null;
    }
}
