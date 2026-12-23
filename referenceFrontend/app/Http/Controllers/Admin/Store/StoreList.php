<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\ApiClient\ApiPool;
use App\ApiClient\ListNeighbors;
use App\ApiClient\PendingCall;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\NeighborsRead;

/**
 * The Store's list of items as it declares itself (ADM-1): no filter, search or order of its own, since the
 * page draws none. The server gives each caller the items the list gives them, so an item's neighbors are
 * read with nothing but the item's id.
 */
final readonly class StoreList implements NeighborsRead
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.store.index';

    /** The operation that answers the list. */
    public const string OPERATION = 'listItems';

    /** @param  ApiPool  $pool  The request's reads sent together, for the read of an item's neighbors. */
    public function __construct(
        private ApiPool $pool,
    ) {}

    /** The list's declaration, which AdminItemsServiceProvider registers. */
    public static function declaration(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            neighbors: self::class,
        );
    }

    /**
     * Ask for an item's neighbors in the list, which the page draws with no filter.
     *
     * @param  ListQuery  $query  The list's query, as its reader kept it.
     * @return PendingCall<ListNeighbors>
     */
    #[\Override]
    public function askNeighbors(string $recordId, ListQuery $query): PendingCall
    {
        return $this->pool->readItemNeighbors($recordId);
    }
}
