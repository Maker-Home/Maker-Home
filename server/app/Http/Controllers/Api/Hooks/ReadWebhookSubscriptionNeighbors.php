<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hooks;

use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Models\Hooks\WebhookSubscription;
use App\Services\Hooks\WebhookSubscriptions;

/**
 * Read where an outgoing webhook subscription stands in the list of subscriptions (docs/design.md ADM-1,
 * INT-8): the subscriptions before and after it in the list's own order, the newest first, its place and
 * the total, so that a subscription's page can step through the list it was opened from. The list takes no
 * filter and shows every caller who may read it every subscription that holds, so the read takes no field
 * and asks the list's permission and nothing more; a removed subscription, and a piece of hardware's own,
 * are not found, as reading them is not. Each neighbor is named by its URL, as the list's row gives it;
 * nothing of a signing secret is in the answer. The list is worked out afresh and nothing is kept.
 */
final readonly class ReadWebhookSubscriptionNeighbors
{
    /**
     * @param  WebhookSubscriptions  $subscriptions  The list.
     */
    public function __construct(private WebhookSubscriptions $subscriptions) {}

    /**
     * The subscription's place.
     *
     * @param  WebhookSubscription  $webhookSubscriptionId  The subscription the path named.
     */
    public function __invoke(WebhookSubscription $webhookSubscriptionId): ListNeighbors
    {
        $neighbors = $this->subscriptions->neighbors($webhookSubscriptionId);

        return ListNeighbors::of($neighbors->map(static fn (WebhookSubscription $subscription): ListNeighbor => new ListNeighbor($subscription->publicId(), $subscription->address ?? throw new \LogicException('A subscription an admin made has an address.'))));
    }
}
