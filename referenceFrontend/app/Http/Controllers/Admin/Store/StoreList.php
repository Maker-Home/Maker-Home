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
 * The Store's list of items as it declares itself (docs/design.md ADM-1, SVC-1, listItems,
 * readItemNeighbors): every item the person may see, as the Store's page draws it, with no filter, search or
 * order of its own, since the page draws none and reads only its page. An item's page opened from it steps
 * through it, its neighbors read from the server with nothing but the item's id; the server gives each caller
 * the items the list gives them, a person who may manage items every one, anyone else those offered.
 */
final readonly class StoreList implements NeighborsRead
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.store.index';

    /** The operation that answers the list. */
    public const string OPERATION = 'listItems';

    /**
     * @param  ApiPool  $pool  The request's reads sent together, for the read of an item's neighbors.
     */
    public function __construct(
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration, which AdminItemsServiceProvider registers.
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
     * Ask for an item's neighbors in the list, which the page draws with no filter.
     *
     * @param  string  $recordId  The item's id.
     * @param  ListQuery  $query  The list's query, as its reader kept it.
     * @return PendingCall<ListNeighbors>
     */
    #[\Override]
    public function askNeighbors(string $recordId, ListQuery $query): PendingCall
    {
        return $this->pool->readItemNeighbors($recordId);
    }
}
