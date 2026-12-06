<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Places;

use App\ApiClient\ApiPool;
use App\ApiClient\ListNeighbors;
use App\ApiClient\PendingCall;
use App\Support\Admin\Lists\BuiltInView;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\NeighborsRead;

/**
 * The list of areas as it declares itself (docs/design.md ADM-1, ACC-29, listAreas, readAreaNeighbors):
 * every area the person may see, as the Areas page draws it, with the one filter of the retired, shown from
 * the start, and its built-in view Deleted, and no search or order of its own: the page reads the list whole
 * and draws it as its tree. An area's page opened from it steps through it in the list's own order, by name,
 * its neighbors read from the server with the same filter; the server gives each caller the areas the list
 * gives them, an area's steward those of their own area alone.
 */
final readonly class AreaList implements NeighborsRead
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.areas.index';

    /** The operation that answers the list. */
    public const string OPERATION = 'listAreas';

    /**
     * @param  ApiPool  $pool  The request's reads sent together, for the read of an area's neighbors.
     */
    public function __construct(
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration, which AdminPlacesServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            neighbors: self::class,
            filters: [ListFilter::retired()],
            views: [BuiltInView::retired()],
        );
    }

    /**
     * Ask for an area's neighbors in the list, with the filter of the retired.
     *
     * @param  string  $recordId  The area's id.
     * @param  ListQuery  $query  The list's query, as its reader kept it.
     * @return PendingCall<ListNeighbors>
     */
    #[\Override]
    public function askNeighbors(string $recordId, ListQuery $query): PendingCall
    {
        return $this->pool->readAreaNeighbors($recordId, retired: $query->bool(ListFilter::RETIRED));
    }
}
