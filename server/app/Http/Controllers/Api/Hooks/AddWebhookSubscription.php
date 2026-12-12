<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hooks;

use App\Contracts\Hooks\OutboundHttp;
use App\Http\Requests\Hooks\AddWebhookSubscriptionRequest;
use App\Http\Resources\Hooks\AddedWebhookSubscription;
use App\Http\Resources\Hooks\WebhookSubscription;
use App\Services\Hooks\WebhookSubscriptions;
use App\Support\Refusal;

/**
 * Subscribe an outside address to chosen hooks (docs/design.md INT-8, SEC-65), behind a standing
 * reauthentication. The answer carries the signing secret, this once and never again.
 *
 * An address the server may not call now is refused with `addressRefused`; where it points is checked
 * again at every delivery. A delivery carries the hook's ids and the names of the fields that changed, and
 * never a value of the record.
 */
final readonly class AddWebhookSubscription
{
    /**
     * @param  WebhookSubscriptions  $subscriptions  The subscriptions.
     * @param  OutboundHttp  $http  Says whether the address may be called.
     */
    public function __construct(
        private WebhookSubscriptions $subscriptions,
        private OutboundHttp $http,
    ) {}

    /**
     * Subscribe it.
     *
     * @param  AddWebhookSubscriptionRequest  $request  The address and the hooks.
     * @return AddedWebhookSubscription|Refusal A refusal with code `addressRefused`.
     */
    public function __invoke(AddWebhookSubscriptionRequest $request): AddedWebhookSubscription|Refusal
    {
        $address = $request->webhookUrl();
        $checked = $this->http->check($address);
        if ($checked instanceof Refusal) {
            return $checked;
        }
        $added = $this->subscriptions->add($address, $request->hooks());

        return new AddedWebhookSubscription(WebhookSubscription::of($added->subscription, null), $added->signingSecret);
    }
}
