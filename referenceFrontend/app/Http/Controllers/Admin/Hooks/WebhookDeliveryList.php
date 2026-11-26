<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hooks;

use App\ApiClient\ApiClient;
use App\ApiClient\HookName;
use App\ApiClient\Refusal;
use App\ApiClient\WebhookDeliveryList as Deliveries;
use App\ApiClient\WebhookDeliveryState;
use App\Support\Admin\IntegrationWords;
use App\Support\Admin\Lists\BuiltInView;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;

/**
 * The delivery log of the outgoing webhooks as it declares itself (docs/design.md ADM-1, ADM-5, INT-8,
 * listWebhookDeliveries): where a delivery stands and what happened, shown from the start, each in the
 * words its rows read ({@see IntegrationWords}); and the outgoing webhook it went to, which a webhook's
 * page sets, so it has no pill and the page says it in a line of its own. It has no search, no orders,
 * no report and no stepping, since the operation takes no search or order and the server has no report
 * of it and no read of a delivery's neighbors. The contract names no permission on any of its filters.
 * Its built-in views: Waiting, Delivered and Failed. It asks the API for a page of the list with the query
 * as the list's reader kept it.
 */
final readonly class WebhookDeliveryList
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.webhookDeliveries';

    /** The operation that answers the list. */
    public const string OPERATION = 'listWebhookDeliveries';

    /** The filter a webhook's page sets: the outgoing webhook the deliveries went to. */
    public const string WEBHOOK = 'webhookSubscriptionId';

    /**
     * @param  ApiClient  $api  The API.
     */
    public function __construct(
        private ApiClient $api,
    ) {}

    /**
     * The list's declaration, which AdminHooksServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        $states = [];
        $views = [];
        foreach (WebhookDeliveryState::cases() as $state) {
            $states[$state->value] = IntegrationWords::deliveryState($state);
            $views[] = new BuiltInView(IntegrationWords::deliveryState($state), ['state' => $state->value]);
        }
        $hooks = [];
        foreach (HookName::cases() as $hook) {
            $hooks[$hook->value] = IntegrationWords::hook($hook);
        }

        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            filters: [
                ListFilter::choice('state', 'Status', $states)->shownFromStart(),
                ListFilter::choice('hookName', 'What happened', $hooks)->shownFromStart(),
                ListFilter::record(self::WEBHOOK, 'Webhook', null)->setElsewhere(),
            ],
            views: $views,
        );
    }

    /**
     * A page of the list.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): Deliveries|Refusal
    {
        return $this->api->listWebhookDeliveries(
            webhookSubscriptionId: $query->get(self::WEBHOOK),
            state: WebhookDeliveryState::tryFrom($query->get('state') ?? ''),
            hookName: HookName::tryFrom($query->get('hookName') ?? ''),
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        );
    }
}
