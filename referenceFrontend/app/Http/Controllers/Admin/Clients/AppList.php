<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Clients;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\ClientList;
use App\ApiClient\ListNeighbors;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\NeighborsRead;

/**
 * The list of apps, the registered clients, as it declares itself (docs/design.md ADM-1, API-14, listClients,
 * readClientNeighbors): no filter, no search and no order of its own, the newest first, its page alone in its
 * address. It draws no bar. An app's page opened from it steps through it, its neighbors read from the server
 * with nothing but the app's id.
 */
final readonly class AppList implements NeighborsRead
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.clients.index';

    /** The operation that answers the list. */
    public const string OPERATION = 'listClients';

    /**
     * @param  ApiClient  $api  The API.
     * @param  ApiPool  $pool  The request's reads sent together, for the read of an app's neighbors.
     */
    public function __construct(
        private ApiClient $api,
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration, which AdminClientsServiceProvider registers.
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
    public function page(ListQuery $query): ClientList|Refusal
    {
        return $this->api->listClients($query->get(ListDeclaration::CURSOR), returnTotalSize: true);
    }

    /**
     * Ask for an app's neighbors in the list, which takes no filter.
     *
     * @param  string  $recordId  The app's id.
     * @param  ListQuery  $query  The list's query, as its reader kept it.
     * @return PendingCall<ListNeighbors>
     */
    #[\Override]
    public function askNeighbors(string $recordId, ListQuery $query): PendingCall
    {
        return $this->pool->readClientNeighbors($recordId);
    }
}
