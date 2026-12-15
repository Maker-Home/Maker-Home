<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Accounts;

use App\ApiClient\ApiPool;
use App\ApiClient\ListNeighbors;
use App\ApiClient\PendingCall;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\NeighborsRead;

/**
 * The orders to pay one person's credit out, as the list on the Billing tab of their page declares itself
 * (docs/design.md ADM-1, ADM-2, PAY-41, listPersonCreditPayoutOrders, readCreditPayoutOrderNeighbors): no
 * search, no filters of its own, no orders, the newest first, confirmed or not. Its route is the person's
 * page (App\Http\Controllers\Admin\People\ShowPerson), whose Credit paid out card draws the list a page at a time; the route takes the person's id, the filter of
 * the person, set elsewhere, which the list's reader takes from the path. An order's page opened from a row
 * of that list steps through the person's orders, its neighbors read from the server with the person's id
 * and the order's.
 */
final readonly class PayoutOrderList implements NeighborsRead
{
    /** The named route of the list, the person's page, which takes the person's id. */
    public const string ROUTE = 'admin.people.show';

    /** The operation that answers the list. */
    public const string OPERATION = 'listPersonCreditPayoutOrders';

    /** The route's parameter: the person's id. */
    public const string PARAMETER = 'personId';

    /**
     * @param  ApiPool  $pool  The request's reads sent together, for the read of an order's neighbors.
     */
    public function __construct(
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration, which AdminAccountsServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            neighbors: self::class,
            filters: [
                ListFilter::record(self::PARAMETER, 'Person', null)->setElsewhere(),
            ],
            routeParameters: [self::PARAMETER],
        );
    }

    /**
     * Ask for an order's neighbors among the person's orders.
     *
     * @param  string  $recordId  The order's id.
     * @param  ListQuery  $query  The list's query, as its reader kept it, the person among it.
     * @return ?PendingCall<ListNeighbors> Null where the address names no person.
     */
    #[\Override]
    public function askNeighbors(string $recordId, ListQuery $query): ?PendingCall
    {
        $personId = $query->get(self::PARAMETER);

        return $personId === null ? null : $this->pool->readCreditPayoutOrderNeighbors($personId, $recordId);
    }
}
