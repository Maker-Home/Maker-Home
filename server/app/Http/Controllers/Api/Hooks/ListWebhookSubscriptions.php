<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hooks;

use App\Http\Requests\Hooks\ListWebhookSubscriptionsRequest;
use App\Http\Resources\Hooks\WebhookSubscription;
use App\Http\Resources\Hooks\WebhookSubscriptionList;
use App\Models\Hooks\WebhookSubscription as WebhookSubscriptionRecord;
use App\Services\Hooks\WebhookDeliveries;
use App\Services\Hooks\WebhookSubscriptions;
use App\Support\Refusal;

/**
 * List the outgoing webhook subscriptions (docs/design.md INT-8, ADM-5, PRM-8): those that hold, the
 * newest first, each with when a delivery on it was last taken. Filtered to those that carry personal
 * data, it gives a list of the report of who may do what.
 */
final readonly class ListWebhookSubscriptions
{
    /**
     * @param  WebhookSubscriptions  $subscriptions  The subscriptions.
     * @param  WebhookDeliveries  $deliveries  When each last had a delivery taken.
     */
    public function __construct(
        private WebhookSubscriptions $subscriptions,
        private WebhookDeliveries $deliveries,
    ) {}

    /**
     * One page of the subscriptions.
     *
     * @param  ListWebhookSubscriptionsRequest  $request  The filter and the page.
     * @return WebhookSubscriptionList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListWebhookSubscriptionsRequest $request): WebhookSubscriptionList|Refusal
    {
        $page = $this->subscriptions->page($request->page(), $request->carriesPersonalData());
        if ($page instanceof Refusal) {
            return $page;
        }
        $last = $this->deliveries->lastDeliveredAt(array_map(static fn (WebhookSubscriptionRecord $subscription): int => $subscription->id, $page->items));
        $items = [];
        foreach ($page->items as $subscription) {
            $items[] = WebhookSubscription::of($subscription, $last[$subscription->id] ?? null);
        }

        return new WebhookSubscriptionList($items, $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
