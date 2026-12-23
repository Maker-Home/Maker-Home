<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hooks;

use App\Contracts\Hooks\OutboundHttp;
use App\Http\Requests\Hooks\ChangeWebhookSubscriptionRequest;
use App\Http\Resources\Hooks\ChangedWebhookSubscription;
use App\Http\Resources\Hooks\WebhookSubscription;
use App\Models\Hooks\WebhookSubscription as WebhookSubscriptionRecord;
use App\Services\Hooks\WebhookDeliveries;
use App\Services\Hooks\WebhookSubscriptions;
use App\Support\Refusal;

/**
 * Change an outgoing webhook subscription (INT-8, SEC-65), behind a reauthentication each time: only the
 * fields sent are changed. A new address gets a new signing secret, answered this once; otherwise the
 * secret stays as it is. A new address the server may not call now is refused with `addressRefused`.
 */
final readonly class ChangeWebhookSubscription
{
    /** The subscriptions, the delivery log that says when one last had a delivery taken, and the check of whether an address may be called. */
    public function __construct(
        private WebhookSubscriptions $subscriptions,
        private WebhookDeliveries $deliveries,
        private OutboundHttp $http,
    ) {}

    /**
     * Change it.
     *
     * @param  WebhookSubscriptionRecord  $webhookSubscriptionId  One that holds.
     * @return ChangedWebhookSubscription|Refusal A refusal with code `addressRefused`.
     */
    public function __invoke(ChangeWebhookSubscriptionRequest $request, WebhookSubscriptionRecord $webhookSubscriptionId): ChangedWebhookSubscription|Refusal
    {
        $url = $request->webhookUrl();
        if ($url !== null) {
            $checked = $this->http->check($url);
            if ($checked instanceof Refusal) {
                return $checked;
            }
        }
        $changed = $this->subscriptions->change($webhookSubscriptionId, $url, $request->hooks());
        $subscription = $changed->subscription;

        return new ChangedWebhookSubscription(
            WebhookSubscription::of($subscription, $this->deliveries->lastDeliveredAt([$subscription->id])[$subscription->id] ?? null),
            $changed->signingSecret,
        );
    }
}
