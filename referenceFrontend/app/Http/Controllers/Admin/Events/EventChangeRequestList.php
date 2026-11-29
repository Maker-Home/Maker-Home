<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiPool;
use App\ApiClient\ListNeighbors;
use App\ApiClient\PendingCall;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\NeighborsRead;

/**
 * The requests to move or cancel one class as the list declares itself (docs/design.md ADM-1, EVT-11,
 * listEventChangeRequests, readEventChangeRequestNeighbors): no search, no orders, the newest first, every
 * one to an admin who runs events and to an instructor their own, as the API decides. Its route is the class's
 * page ({@see ShowEvent}), which draws no list of them, only the line that leads to the request that waits; the
 * route takes the class's id, the filter of the class, set elsewhere, which the list's reader takes from the
 * path. A request's page opened from that line steps through the class's requests, its neighbors read from the
 * server with the class's id and the request's.
 */
final readonly class EventChangeRequestList implements NeighborsRead
{
    /** The named route of the list, the class's page, which takes the class's id. */
    public const string ROUTE = 'admin.events.show';

    /** The operation that answers the list. */
    public const string OPERATION = 'listEventChangeRequests';

    /** The route's parameter: the class's id. */
    public const string PARAMETER = 'eventId';

    /**
     * @param  ApiPool  $pool  The request's reads sent together, for the read of a request's neighbors.
     */
    public function __construct(
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration, which EventsAdminServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            neighbors: self::class,
            filters: [
                ListFilter::record(self::PARAMETER, 'Class', null)->setElsewhere(),
            ],
            routeParameters: [self::PARAMETER],
        );
    }

    /**
     * Ask for a request's neighbors among its class's requests.
     *
     * @param  string  $recordId  The request's id.
     * @param  ListQuery  $query  The list's query, as its reader kept it, the class among it.
     * @return ?PendingCall<ListNeighbors> Null where the address names no class.
     */
    #[\Override]
    public function askNeighbors(string $recordId, ListQuery $query): ?PendingCall
    {
        $eventId = $query->get(self::PARAMETER);

        return $eventId === null ? null : $this->pool->readEventChangeRequestNeighbors($eventId, $recordId);
    }
}
