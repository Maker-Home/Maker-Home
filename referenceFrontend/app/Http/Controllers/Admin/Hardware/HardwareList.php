<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\ApiPool;
use App\ApiClient\ListNeighbors;
use App\ApiClient\PendingCall;
use App\Support\Admin\Lists\BuiltInView;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\NeighborsRead;

/**
 * The list of hardware as it declares itself (docs/design.md ADM-1, ADM-16, listHardware,
 * readHardwareNeighbors): every piece the person may see, by name, as the Hardware page draws it, with no
 * filter, search or order of its own, since the page draws none: the page reads the list whole and draws no
 * bar. A piece's page opened from it steps through it, its neighbors read from the server with nothing but
 * the piece's id; the server gives each caller the pieces the list gives them, an area's steward those of
 * their own area alone.
 */
final readonly class HardwareList implements NeighborsRead
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.hardware.index';

    /** The operation that answers the list. */
    public const string OPERATION = 'listHardware';

    /**
     * @param  ApiPool  $pool  The request's reads sent together, for the read of a piece's neighbors.
     */
    public function __construct(
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration, which AdminHardwareServiceProvider registers.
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
     * Ask for a piece's neighbors in the list, with the filter of the retired.
     *
     * @param  string  $recordId  The piece's id.
     * @param  ListQuery  $query  The list's query, as its reader kept it.
     * @return PendingCall<ListNeighbors>
     */
    #[\Override]
    public function askNeighbors(string $recordId, ListQuery $query): PendingCall
    {
        return $this->pool->readHardwareNeighbors($recordId, retired: $query->bool(ListFilter::RETIRED));
    }
}
