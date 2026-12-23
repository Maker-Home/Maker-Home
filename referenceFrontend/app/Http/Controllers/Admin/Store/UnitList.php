<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\ApiClient\ApiPool;
use App\ApiClient\ListNeighbors;
use App\ApiClient\PendingCall;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\NeighborsRead;

/**
 * The units of one item, as the Units card on the item's page declares them (ADM-1, SVC-12).
 *
 * The item is the one filter, set by the page's path; the card pages by its own cursor, which is no field of
 * this list, so the list's address is the item's page alone. An address that names no item asks no neighbors.
 */
final readonly class UnitList implements NeighborsRead
{
    /** The named route of the item's page, which holds the list. */
    public const string ROUTE = 'admin.store.show';

    /** The operation that answers the list. */
    public const string OPERATION = 'listItemUnits';

    /** The route's parameter: the item's id. */
    public const string PARAMETER = 'itemId';

    /** @param  ApiPool  $pool  The request's reads sent together, for the read of a unit's neighbors. */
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
            filters: [ListFilter::record(self::PARAMETER, 'Item', null)->setElsewhere()],
            routeParameters: [self::PARAMETER],
        );
    }

    /**
     * Ask for a unit's neighbors among its item's units, the item from the list's address.
     *
     * @param  ListQuery  $query  The list's query, as its reader kept it, the item among it.
     * @return ?PendingCall<ListNeighbors> Null where the address names no item.
     */
    #[\Override]
    public function askNeighbors(string $recordId, ListQuery $query): ?PendingCall
    {
        $itemId = $query->get(self::PARAMETER);

        return $itemId === null ? null : $this->pool->readItemUnitNeighbors($itemId, $recordId);
    }
}
