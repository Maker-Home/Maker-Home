<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hooks;

use App\ApiClient\ApiClient;
use App\ApiClient\IncomingWebhookList as Calls;
use App\ApiClient\IncomingWebhookState;
use App\ApiClient\Refusal;
use App\Support\Admin\IntegrationWords;
use App\Support\Admin\Lists\BuiltInView;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;

/**
 * The log of incoming webhooks as it declares itself (docs/design.md ADM-1, OPS-13, INT-9,
 * listIncomingWebhooks): where a message stands, in the words its rows read ({@see IntegrationWords}),
 * and the plugin it came to, its choices read by {@see PluginChoices}, both shown from the start. A person
 * who may not see plugins is offered Any alone. It has no search, no orders, no report and no stepping,
 * since the operation takes no search or order and the server has no report of it and no read of a
 * message's neighbors. The contract names no permission on any of its filters. Its built-in views are
 * each status: Waiting, Processed, Failed and Rejected. It asks the API for a page of the list with the
 * query as the list's reader kept it.
 */
final readonly class IncomingWebhookList
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.incomingWebhooks';

    /** The operation that answers the list. */
    public const string OPERATION = 'listIncomingWebhooks';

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
        foreach (IncomingWebhookState::cases() as $state) {
            $states[$state->value] = IntegrationWords::incomingState($state);
            $views[] = new BuiltInView(IntegrationWords::incomingState($state), ['state' => $state->value]);
        }

        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            filters: [
                ListFilter::choice('state', 'Status', $states)->shownFromStart(),
                ListFilter::record('pluginId', 'Plugin', PluginChoices::class)->shownFromStart(),
            ],
            views: $views,
        );
    }

    /**
     * A page of the list.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): Calls|Refusal
    {
        return $this->api->listIncomingWebhooks(
            pluginId: $query->get('pluginId'),
            state: IncomingWebhookState::tryFrom($query->get('state') ?? ''),
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        );
    }
}
