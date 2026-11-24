<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hooks;

use App\Contracts\Hooks\OutboundHttp;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Hooks\ChangeWebhookSubscriptionRequest;
use App\Http\Resources\Hooks\ChangedWebhookSubscription;
use App\Http\Resources\Hooks\WebhookSubscription;
use App\Models\Hooks\WebhookSubscription as WebhookSubscriptionRecord;
use App\Services\Hooks\WebhookDeliveries;
use App\Services\Hooks\WebhookSubscriptions;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Change an outgoing webhook subscription (docs/design.md INT-8, SEC-65, R70), behind a reauthentication each
 * time: only the fields sent are changed. A new address gets a new signing secret, answered this once;
 * otherwise the secret stays as it is.
 *
 * A subscription that will carry personal data after the change needs the permission to export it, so
 * personal data cannot be sent to a new address, or newly sent, by a caller who may not export it
 * (`exportPermissionNeeded`). That is asked again of the row as it stands under its lock, so another
 * request marking it as carrying personal data meanwhile does not let the change through. A new address the server may not call now is refused with `addressRefused`.
 */
final readonly class ChangeWebhookSubscription
{
    /**
     * @param  WebhookSubscriptions  $subscriptions  The subscriptions.
     * @param  WebhookDeliveries  $deliveries  When it last had a delivery taken.
     * @param  OutboundHttp  $http  Says whether the address may be called.
     * @param  PermissionAnswer  $permissions  Whether the caller may export personal data.
     */
    public function __construct(
        private WebhookSubscriptions $subscriptions,
        private WebhookDeliveries $deliveries,
        private OutboundHttp $http,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangeWebhookSubscriptionRequest  $request  What to change.
     * @param  WebhookSubscriptionRecord  $webhookSubscriptionId  The subscription the path named, one that holds.
     * @return ChangedWebhookSubscription|Refusal A refusal with code `exportPermissionNeeded` or `addressRefused`.
     */
    public function __invoke(ChangeWebhookSubscriptionRequest $request, WebhookSubscriptionRecord $webhookSubscriptionId): ChangedWebhookSubscription|Refusal
    {
        $carries = $request->carriesPersonalData();
        $mayExport = $this->permissions->forOperation(Caller::of($request), Permission::ReportsReportRunExportPersonalData) === true;
        if (($carries ?? $webhookSubscriptionId->carries_personal_data) && ! $mayExport) {
            return WebhookSubscriptions::exportPermissionNeeded();
        }
        $address = $request->address();
        if ($address !== null) {
            $checked = $this->http->check($address);
            if ($checked instanceof Refusal) {
                return $checked;
            }
        }
        $changed = $this->subscriptions->change($webhookSubscriptionId, $address, $request->hooks(), $carries, $mayExport);
        if ($changed instanceof Refusal) {
            return $changed;
        }
        $subscription = $changed->subscription;

        return new ChangedWebhookSubscription(
            WebhookSubscription::of($subscription, $this->deliveries->lastDeliveredAt([$subscription->id])[$subscription->id] ?? null),
            $changed->signingSecret,
        );
    }
}
