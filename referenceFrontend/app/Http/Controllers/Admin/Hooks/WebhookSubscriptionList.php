<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hooks;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\ListNeighbors;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\ApiClient\WebhookSubscriptionList as Subscriptions;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\NeighborsRead;

/**
 * The list of outgoing webhook subscriptions as it declares itself (docs/design.md ADM-1, ADM-5, INT-8,
 * listWebhookSubscriptions, readWebhookSubscriptionNeighbors): no filter, no search and no order of its own,
 * the newest first, its page alone in its address. It draws no bar. A subscription's page opened from it steps
 * through it, its neighbors read from the server with nothing but the subscription's id.
 */
final readonly class WebhookSubscriptionList implements NeighborsRead
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.webhooks';

    /** The operation that answers the list. */
    public const string OPERATION = 'listWebhookSubscriptions';

    /**
     * @param  ApiClient  $api  The API.
     * @param  ApiPool  $pool  The request's reads sent together, for the read of a subscription's neighbors.
     */
    public function __construct(
        private ApiClient $api,
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration, which AdminHooksServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            neighbors: self::class,
        );
    }

    /**
     * A page of the list.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): Subscriptions|Refusal
    {
        return $this->api->listWebhookSubscriptions(cursor: $query->get(ListDeclaration::CURSOR), returnTotalSize: true);
    }

    /**
     * Ask for a subscription's neighbors in the list, which takes no filter.
     *
     * @param  string  $recordId  The subscription's id.
     * @param  ListQuery  $query  The list's query, as its reader kept it.
     * @return PendingCall<ListNeighbors>
     */
    #[\Override]
    public function askNeighbors(string $recordId, ListQuery $query): PendingCall
    {
        return $this->pool->readWebhookSubscriptionNeighbors($recordId);
    }
}
