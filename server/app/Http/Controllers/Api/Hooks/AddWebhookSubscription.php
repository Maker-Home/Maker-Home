<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hooks;

use App\Contracts\Hooks\OutboundHttp;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Hooks\AddWebhookSubscriptionRequest;
use App\Http\Resources\Hooks\AddedWebhookSubscription;
use App\Http\Resources\Hooks\WebhookSubscription;
use App\Services\Hooks\WebhookSubscriptions;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Subscribe an outside address to chosen hooks (docs/design.md INT-8, REP-7, SEC-65), behind a standing
 * reauthentication. The answer carries the signing secret, this once and never again.
 *
 * A subscription marked as carrying personal data needs the permission to export personal data, asked of
 * the permission function, and is refused with `exportPermissionNeeded` without it. An address the server
 * may not call now is refused with `addressRefused`; where it points is checked again at every delivery.
 *
 * A delivery carries the ids and the names of the fields that changed, and the hook's facts only on a
 * subscription marked as carrying personal data. Each delivery on such a subscription is recorded as an
 * export of the people it names, and the board is told when personal data starts to go to an address it
 * did not go to before.
 */
final readonly class AddWebhookSubscription
{
    /**
     * @param  WebhookSubscriptions  $subscriptions  The subscriptions.
     * @param  OutboundHttp  $http  Says whether the address may be called.
     * @param  PermissionAnswer  $permissions  Whether the caller may export personal data.
     */
    public function __construct(
        private WebhookSubscriptions $subscriptions,
        private OutboundHttp $http,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * Subscribe it.
     *
     * @param  AddWebhookSubscriptionRequest  $request  The address, the hooks and whether it carries personal data.
     * @return AddedWebhookSubscription|Refusal A refusal with code `exportPermissionNeeded` or `addressRefused`.
     */
    public function __invoke(AddWebhookSubscriptionRequest $request): AddedWebhookSubscription|Refusal
    {
        $carries = $request->carriesPersonalData();
        if ($carries && $this->permissions->forOperation(Caller::of($request), Permission::ReportsReportRunExportPersonalData) !== true) {
            return self::exportPermissionNeeded();
        }
        $address = $request->address();
        $checked = $this->http->check($address);
        if ($checked instanceof Refusal) {
            return $checked;
        }
        $added = $this->subscriptions->add($address, $request->hooks(), $carries);

        return new AddedWebhookSubscription(WebhookSubscription::of($added->subscription, null), $added->signingSecret);
    }

    /**
     * The refusal of a subscription that would carry personal data for a caller who may not export it.
     */
    public static function exportPermissionNeeded(): Refusal
    {
        return WebhookSubscriptions::exportPermissionNeeded();
    }
}
