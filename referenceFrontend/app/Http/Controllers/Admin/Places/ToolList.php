<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Places;

use App\ApiClient\ApiPool;
use App\ApiClient\ListNeighbors;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\ApiClient\ToolList as Tools;
use App\Http\Controllers\Admin\Sessions\AreaChoices;
use App\Support\Admin\Lists\BuiltInView;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\NeighborsRead;

/**
 * The list of tools as it declares itself (docs/design.md ADM-1, ACC-29, listTools, readToolNeighbors): the
 * area a tool is in, which keeps the tools in it and in every area inside it, whether it is in service and
 * whether it is retired, each shown from the start, with the built-in view Deleted. It has no search and no orders, since the operation takes no
 * search or order. A tool's page opened from it steps through it as it was filtered, by name, its neighbors
 * read from the server with the same filters; the server gives each caller the tools the list gives them,
 * an area's steward those of their own area alone. Its report, `toolList`,
 * takes its filters by the same names, so its Views menu holds the person's own saved views and those
 * others share. The contract names no permission on either filter. It asks the API for
 * a page of the list with the query as the list's reader kept it.
 */
final readonly class ToolList implements NeighborsRead
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.tools.index';

    /** The operation that answers the list. */
    public const string OPERATION = 'listTools';

    /** The report of this list, which takes its filters by the same names. */
    public const string REPORT = 'toolList';

    /**
     * @param  ApiPool  $pool  The request's reads sent together, for the read of a tool's neighbors.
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
            report: self::REPORT,
            neighbors: self::class,
            filters: [
                ListFilter::record('areaId', 'Area', AreaChoices::class)->shownFromStart(),
                ListFilter::yesOrNo('inService', 'In service')->shownFromStart(),
                ListFilter::retired(),
            ],
            views: [BuiltInView::retired()],
        );
    }

    /**
     * A page of the list.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): Tools|Refusal
    {
        return $this->pool->listTools(
            areaId: $query->get('areaId'),
            inService: $query->bool('inService'),
            retired: $query->bool(ListFilter::RETIRED),
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        )->answer();
    }

    /**
     * Ask for a tool's neighbors in the list, filtered as the list was.
     *
     * @param  string  $recordId  The tool's id.
     * @param  ListQuery  $query  The list's query, as its reader kept it.
     * @return PendingCall<ListNeighbors>
     */
    #[\Override]
    public function askNeighbors(string $recordId, ListQuery $query): PendingCall
    {
        return $this->pool->readToolNeighbors($recordId, areaId: $query->get('areaId'), inService: $query->bool('inService'), retired: $query->bool(ListFilter::RETIRED));
    }
}
