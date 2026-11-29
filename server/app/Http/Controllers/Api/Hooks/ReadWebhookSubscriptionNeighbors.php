<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hooks;

use App\Http\Requests\Hooks\ReadWebhookSubscriptionNeighborsRequest;
use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Models\Hooks\WebhookSubscription;
use App\Services\Hooks\WebhookSubscriptions;

/**
 * Read where an outgoing webhook subscription stands in the list of subscriptions (docs/design.md ADM-1,
 * INT-8): the subscriptions before and after it under the list's own filter and order, the newest first, its
 * place and the total, so that a subscription's page can step through the list it was opened from. The list
 * shows every caller who may read it every subscription that holds, so the read asks the list's permission
 * and nothing more; a removed subscription is not found, as reading it is not. One the filter no longer keeps
 * keeps its place by its own order. Each neighbor is named by its URL, as the list's row gives it; nothing of
 * a signing secret is in the answer. The list is worked out afresh and nothing is kept.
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
     * @param  ReadWebhookSubscriptionNeighborsRequest  $request  The list's filter.
     * @param  WebhookSubscription  $webhookSubscriptionId  The subscription the path named.
     */
    public function __invoke(ReadWebhookSubscriptionNeighborsRequest $request, WebhookSubscription $webhookSubscriptionId): ListNeighbors
    {
        $neighbors = $this->subscriptions->neighbors($webhookSubscriptionId, $request->carriesPersonalData());

        return ListNeighbors::of($neighbors->map(static fn (WebhookSubscription $subscription): ListNeighbor => new ListNeighbor($subscription->publicId(), $subscription->address ?? throw new \LogicException('A subscription an admin made has an address.'))));
    }
}
